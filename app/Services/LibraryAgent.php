<?php

namespace App\Services;

use App\Models\Book;
use App\Models\LibraryItem;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The E-Library assistant: an LLM (Gemini) that answers by calling tools
 * which run real queries against the library database.
 *
 * The model never writes to the database. save_to_library only returns a
 * proposed action; the app shows a Confirm button and the user's tap calls
 * the normal POST /api/library endpoint.
 */
class LibraryAgent
{
    private const MAX_STEPS = 5;

    public function __construct(private ?User $user) {}

    /**
     * @param  array<int, array{role: string, content: string}>  $messages
     * @return array{reply: string, actions: array, tools: array}
     */
    public function chat(array $messages): array
    {
        $key = config('services.gemini.key');
        if (! $key) {
            throw new RuntimeException('The AI assistant is not configured on the server.', 503);
        }

        $contents = [];
        foreach ($messages as $m) {
            $contents[] = [
                'role'  => $m['role'] === 'assistant' ? 'model' : 'user',
                'parts' => [['text' => $m['content']]],
            ];
        }

        $actions = [];
        $trace = [];

        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $content = $this->generate($key, $contents);
            $parts = $content['parts'] ?? [];
            $calls = array_values(array_filter($parts, fn ($p) => isset($p['functionCall'])));

            if (! $calls) {
                $text = trim(implode('', array_map(fn ($p) => $p['text'] ?? '', $parts)));
                return [
                    'reply'   => $text !== '' ? $text : 'I could not find an answer. Try rephrasing your question.',
                    'actions' => $actions,
                    'tools'   => $trace,
                ];
            }

            // Keep the model's turn exactly as returned, then answer each call.
            $contents[] = ['role' => 'model', 'parts' => $parts];

            $responses = [];
            foreach ($calls as $part) {
                $name = $part['functionCall']['name'];
                $args = $part['functionCall']['args'] ?? [];
                $trace[] = ['name' => $name, 'args' => $args];

                $result = $this->runTool($name, (array) $args, $actions);
                $responses[] = ['functionResponse' => ['name' => $name, 'response' => ['result' => $result]]];
            }
            $contents[] = ['role' => 'user', 'parts' => $responses];
        }

        return [
            'reply'   => 'That took too many steps. Please ask a simpler question.',
            'actions' => $actions,
            'tools'   => $trace,
        ];
    }

    // ---------- Gemini ----------

    private function generate(string $key, array $contents): array
    {
        $model = config('services.gemini.model');
        $payload = [
            'systemInstruction' => ['parts' => [['text' => $this->systemPrompt()]]],
            'contents'          => $contents,
            'tools'             => [['functionDeclarations' => $this->toolDeclarations()]],
            'generationConfig'  => ['temperature' => 0.3],
        ];

        // Free-tier Gemini is often busy (429/5xx). Retry twice with a short pause before giving up.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $res = Http::withHeaders(['x-goog-api-key' => $key])
                    ->connectTimeout(10) // a blocked network fails fast; a slow model gets the full wait below
                    ->timeout((int) config('services.gemini.timeout'))
                    ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", $payload);
            } catch (\Throwable $e) {
                Log::error('Gemini request failed: '.$e->getMessage());
                throw new RuntimeException('Cannot reach Google AI from the server.'.$this->detail($e->getMessage()), 503);
            }

            if (! ($res->status() === 429 || $res->serverError())) {
                break;
            }
            Log::warning("Gemini busy ({$res->status()}), attempt ".($attempt + 1));
            if ($attempt < 2) {
                sleep(2 * ($attempt + 1));
            }
        }

        if ($res->status() === 429 || $res->serverError()) {
            $google = $res->json('error.message') ?? $res->body();
            throw new RuntimeException(
                'The assistant is busy right now. Try again in a moment.'.$this->detail("[{$res->status()}] {$google}"),
                503
            );
        }
        if ($res->failed()) {
            $google = $res->json('error.message') ?? $res->body();
            Log::error("Gemini error {$res->status()}: {$google}");

            $keyProblem = in_array($res->status(), [401, 403], true) || str_contains((string) $google, 'API key');
            $why = $keyProblem ? 'Check the Gemini API key in .env.' : 'The AI request was rejected.';
            throw new RuntimeException($why.$this->detail("[{$res->status()}] {$google}"), 502);
        }

        return $res->json('candidates.0.content') ?? ['parts' => []];
    }

    /** Shows Google's own message only while APP_DEBUG is on (local development). */
    private function detail(string $message): string
    {
        return config('app.debug') ? ' (Details: '.mb_substr($message, 0, 300).')' : '';
    }

    private function systemPrompt(): string
    {
        $categories = Book::query()->distinct()->orderBy('category')->pluck('category')->implode(', ');
        return <<<TXT
You are the E-Library assistant for a catalog of public-domain books from Project Gutenberg.
Answer ONLY from tool results. Never invent titles, authors, ids or descriptions.
Use search_books to find books, get_book_details for one book, compare_books to compare 2 to 4 books,
list_categories for genres, my_library for the user's saved books, and save_to_library when the user asks to save a book.
save_to_library only proposes the save; tell the user to press Confirm. Never claim a book was saved.
If a search finds nothing, say so and try one broader search before giving up.
Be brief: short sentences, mention book titles and authors, plain text without markdown tables.
Available categories: {$categories}.
{$this->userLine()}
TXT;
    }

    private function userLine(): string
    {
        return $this->user
            ? 'The user is signed in as a member and has a personal library.'
            : 'The user is a guest. Guests cannot save books; suggest logging in if they ask to save.';
    }

    private function toolDeclarations(): array
    {
        return [
            [
                'name' => 'search_books',
                'description' => 'Search the catalog by words in the title, author, category or description.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'query'    => ['type' => 'STRING', 'description' => 'Keywords, e.g. "sea adventure" or "Austen".'],
                    'category' => ['type' => 'STRING', 'description' => 'Exact category name (optional).'],
                    'limit'    => ['type' => 'INTEGER', 'description' => 'Max results, default 5, max 10.'],
                ]],
            ],
            [
                'name' => 'get_book_details',
                'description' => 'Get full details of one book by its id.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'book_id' => ['type' => 'INTEGER'],
                ], 'required' => ['book_id']],
            ],
            [
                'name' => 'compare_books',
                'description' => 'Get side-by-side details for 2 to 4 books by id.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'book_ids' => ['type' => 'ARRAY', 'items' => ['type' => 'INTEGER']],
                ], 'required' => ['book_ids']],
            ],
            [
                'name' => 'list_categories',
                'description' => 'List all categories with how many books each has.',
            ],
            [
                'name' => 'my_library',
                'description' => "List the signed-in user's saved books and which are favorites.",
            ],
            [
                'name' => 'save_to_library',
                'description' => 'Propose saving a book to the user\'s library. The user must confirm in the app.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'book_id' => ['type' => 'INTEGER'],
                ], 'required' => ['book_id']],
            ],
        ];
    }

    // ---------- Tools (real queries) ----------

    private function runTool(string $name, array $args, array &$actions): array
    {
        return match ($name) {
            'search_books'     => $this->searchBooks($args),
            'get_book_details' => $this->bookDetails((int) ($args['book_id'] ?? 0)),
            'compare_books'    => $this->compareBooks((array) ($args['book_ids'] ?? [])),
            'list_categories'  => ['categories' => Book::query()->selectRaw('category, COUNT(*) as total')
                                        ->groupBy('category')->orderBy('category')->get()->toArray()],
            'my_library'       => $this->myLibrary(),
            'save_to_library'  => $this->proposeSave((int) ($args['book_id'] ?? 0), $actions),
            default            => ['error' => "Unknown tool {$name}."],
        };
    }

    private function brief(Book $b, bool $full = false): array
    {
        $out = [
            'id' => $b->id, 'title' => $b->title, 'author' => $b->author,
            'category' => $b->category, 'language' => $b->language,
        ];
        if ($full) {
            $out['description'] = $b->description;
        } elseif ($b->description) {
            $out['summary'] = mb_substr($b->description, 0, 200);
        }
        return $out;
    }

    private function searchBooks(array $args): array
    {
        $limit = max(1, min((int) ($args['limit'] ?? 5), 10));
        $words = array_values(array_filter(preg_split('/\s+/', mb_strtolower(trim((string) ($args['query'] ?? ''))))));
        $query = Book::query();

        if (! empty($args['category'])) {
            $query->where('category', $args['category']);
        }
        if ($words) {
            $query->where(function ($w) use ($words) {
                foreach ($words as $word) {
                    $like = '%'.addcslashes($word, '%_\\').'%';
                    $w->orWhere('title', 'like', $like)->orWhere('author', 'like', $like)
                      ->orWhere('category', 'like', $like)->orWhere('description', 'like', $like);
                }
            });
        }

        $score = function (Book $b) use ($words) {
            $hay = mb_strtolower("{$b->title} {$b->author}");
            $s = 0;
            foreach ($words as $w) {
                $s += (str_contains($hay, $w) ? 3 : 0) + (str_contains(mb_strtolower((string) $b->description), $w) ? 1 : 0);
            }
            return $s;
        };

        $books = $query->limit(60)->get()->sortByDesc($score)->take($limit)->values();

        return [
            'count' => $books->count(),
            'books' => $books->map(fn ($b) => $this->brief($b))->all(),
        ];
    }

    private function bookDetails(int $id): array
    {
        $book = Book::find($id);
        return $book ? $this->brief($book, true) : ['error' => "No book with id {$id}."];
    }

    private function compareBooks(array $ids): array
    {
        $ids = array_slice(array_unique(array_map('intval', $ids)), 0, 4);
        if (count($ids) < 2) {
            return ['error' => 'Give at least two book ids.'];
        }
        return ['books' => Book::whereIn('id', $ids)->get()->map(fn ($b) => $this->brief($b, true))->all()];
    }

    private function myLibrary(): array
    {
        if (! $this->user) {
            return ['error' => 'Guests have no library. Ask the user to log in.'];
        }
        $items = LibraryItem::with('book')->where('user_id', $this->user->id)->latest()->limit(50)->get();
        return [
            'count' => $items->count(),
            'items' => $items->map(fn ($i) => $this->brief($i->book) + ['is_favorite' => $i->is_favorite])->all(),
        ];
    }

    private function proposeSave(int $id, array &$actions): array
    {
        if (! $this->user) {
            return ['error' => 'Guests cannot save books. Ask the user to log in first.'];
        }
        $book = Book::find($id);
        if (! $book) {
            return ['error' => "No book with id {$id}."];
        }
        if (LibraryItem::where('user_id', $this->user->id)->where('book_id', $id)->exists()) {
            return ['status' => 'already_saved', 'title' => $book->title];
        }
        $actions[] = ['type' => 'save_to_library', 'book_id' => $book->id, 'title' => $book->title];
        return ['status' => 'awaiting_user_confirmation', 'title' => $book->title];
    }
}