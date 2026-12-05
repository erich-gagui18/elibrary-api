<?php

namespace App\Services;

use App\Models\Book;
use App\Models\LibraryItem;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The E-Library assistant: an LLM (Groq, with Gemini as backup) that answers by calling tools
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
     * Tries each configured provider (AI_PROVIDERS, default "groq,gemini") that has an API key,
     * so a slow or busy provider does not leave the user without an answer.
     *
     * @param  array<int, array{role: string, content: string}>  $messages
     * @return array{reply: string, actions: array, tools: array}
     */
    public function chat(array $messages): array
    {
        return $this->enforceScope($this->runProviders($messages));
    }

    /**
     * If the model replied with the out-of-scope marker, show the fixed refusal instead,
     * and never pass on any proposed action.
     *
     * @return array{reply: string, actions: array, tools: array, out_of_scope?: bool}
     */
    private function enforceScope(array $result): array
    {
        if (AgentScope::isRefusal((string) ($result['reply'] ?? ''))) {
            return [
                'reply'        => AgentScope::REFUSAL,
                'actions'      => [],
                'tools'        => [],
                'out_of_scope' => true,
            ];
        }

        return $result + ['out_of_scope' => false];
    }

    private function runProviders(array $messages): array
    {
        $order = array_values(array_filter(array_map('trim', explode(',', (string) config('services.ai.providers')))));
        $last = null;

        foreach ($order as $provider) {
            try {
                if ($provider === 'groq' && config('services.groq.key')) {
                    return $this->chatGroq($messages);
                }
                if ($provider === 'gemini' && config('services.gemini.key')) {
                    return $this->chatGemini($messages);
                }
            } catch (RuntimeException $e) {
                Log::warning("AI provider {$provider} failed: ".$e->getMessage());
                $last = $e;
                if (! in_array($e->getCode(), [502, 503], true)) {
                    throw $e;
                }
            }
        }

        throw $last ?? new RuntimeException('The AI assistant is not configured on the server.', 503);
    }

    private function chatGemini(array $messages): array
    {
        $key = config('services.gemini.key');
        if (! $key) {
            throw new RuntimeException('The AI assistant is not configured on the server.', 503);
        }

        $actions = [];
        $trace = [];
        $input = $this->transcript($messages);
        $previous = null;
        $model = null;
        // Everything for one question must finish inside this budget, so the app gets an answer
        // (or a clear message) before its own network timeout instead of hanging on "Thinking…".
        $deadline = microtime(true) + (int) config('services.gemini.budget');

        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $res = $this->interact($key, $input, $previous, $model, $deadline);
            $steps = $res['steps'] ?? [];
            $calls = array_values(array_filter($steps, fn ($s) => ($s['type'] ?? '') === 'function_call'));

            if (! $calls) {
                $text = '';
                foreach ($steps as $s) {
                    if (($s['type'] ?? '') === 'model_output') {
                        foreach ($s['content'] ?? [] as $c) {
                            $text .= $c['text'] ?? '';
                        }
                    }
                }
                $text = trim($text);

                return [
                    'reply'   => $text !== '' ? $text : 'I could not find an answer. Try rephrasing your question.',
                    'actions' => $actions,
                    'tools'   => $trace,
                ];
            }

            // Run each requested tool against the real database and send the results back.
            $results = [];
            foreach ($calls as $call) {
                $name = $call['name'];
                $args = (array) ($call['arguments'] ?? []);
                $trace[] = ['name' => $name, 'args' => $args];

                $out = $this->runTool($name, $args, $actions);
                $results[] = [
                    'type'    => 'function_result',
                    'call_id' => $call['id'],
                    'name'    => $name,
                    'result'  => [['type' => 'text', 'text' => json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
                ];
            }
            $input = $results;
            $previous = $res['id'] ?? null;
        }

        return [
            'reply'   => 'That took too many steps. Please ask a simpler question.',
            'actions' => $actions,
            'tools'   => $trace,
        ];
    }

    // ---------- Groq (OpenAI-compatible chat completions) ----------

    private function chatGroq(array $messages): array
    {
        $key = config('services.groq.key');
        $models = array_values(array_filter(array_map('trim', explode(',', (string) config('services.groq.model')))));
        $deadline = microtime(true) + (int) config('services.groq.budget');

        $actions = [];
        $trace = [];
        $convo = [['role' => 'system', 'content' => $this->systemPrompt()]];
        foreach ($messages as $m) {
            $convo[] = ['role' => $m['role'] === 'assistant' ? 'assistant' : 'user', 'content' => $m['content']];
        }
        $tools = array_map(function ($t) {
            $params = $t['parameters'] ?? ['type' => 'object', 'properties' => new \stdClass];
            return ['type' => 'function', 'function' => ['name' => $t['name'], 'description' => $t['description'], 'parameters' => $params]];
        }, $this->toolDeclarations());

        $mi = 0;
        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $msg = null;
            $lastRes = null;
            $lastError = null;

            // up to 2 attempts per model (small models sometimes produce a malformed tool call)
            for ($try = 0; $try < count($models) * 2 && $msg === null; $try++) {
                $remaining = $deadline - microtime(true);
                if ($remaining < 3) {
                    break;
                }
                $model = $models[min($mi, count($models) - 1)];
                try {
                    $payload = [
                        'model'       => $model,
                        'messages'    => $convo,
                        'tools'       => $tools,
                        'tool_choice' => 'auto',
                        'temperature' => 0.3,
                        'max_tokens'  => 1500,
                    ];
                    if (str_starts_with($model, 'openai/gpt-oss')) {
                        $payload['reasoning_effort'] = 'low'; // keep the hidden thinking short so answers are fast
                    }
                    $res = Http::withToken($key)
                        ->connectTimeout((int) min(10, $remaining))
                        ->timeout((int) max(3, min(20, floor($remaining))))
                        ->post('https://api.groq.com/openai/v1/chat/completions', $payload);
                } catch (\Throwable $e) {
                    Log::error('Groq request failed: '.$e->getMessage());
                    $lastError = $e->getMessage();
                    $mi++;
                    continue;
                }

                if ($res->successful()) {
                    $msg = $res->json('choices.0.message');
                    break;
                }

                $lastRes = $res;
                Log::warning("Groq {$model}: HTTP {$res->status()} ".$res->body());
                $retry = in_array($res->status(), [400, 404, 429, 500, 502, 503, 504], true);
                if (! $retry) {
                    break;
                }
                if ($res->status() !== 400) {
                    $mi++; // busy, rate limited or retired: use the next model
                }
            }

            if ($msg === null) {
                if ($lastRes && in_array($lastRes->status(), [401, 403], true)) {
                    throw new RuntimeException('Check the Groq API key.'.$this->detail((string) $lastRes->body()), 502);
                }
                throw new RuntimeException('The assistant is busy or too slow right now. Try again in a moment.'.$this->detail((string) ($lastRes?->body() ?? $lastError)), 503);
            }

            $calls = $msg['tool_calls'] ?? [];
            if (! $calls) {
                $text = trim((string) ($msg['content'] ?? ''));
                return [
                    'reply'   => $text !== '' ? $text : 'I could not find an answer. Try rephrasing your question.',
                    'actions' => $actions,
                    'tools'   => $trace,
                ];
            }

            $convo[] = ['role' => 'assistant', 'content' => $msg['content'] ?? null, 'tool_calls' => $calls];
            foreach ($calls as $call) {
                $name = $call['function']['name'] ?? '';
                $args = json_decode($call['function']['arguments'] ?? '{}', true);
                $args = is_array($args) ? $args : [];
                $trace[] = ['name' => $name, 'args' => $args];

                $out = $this->runTool($name, $args, $actions);
                $convo[] = [
                    'role'         => 'tool',
                    'tool_call_id' => $call['id'],
                    'content'      => json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ];
            }
        }

        return [
            'reply'   => 'That took too many steps. Please ask a simpler question.',
            'actions' => $actions,
            'tools'   => $trace,
        ];
    }

    // ---------- Gemini (Interactions API) ----------

    /** The first request is plain text, so earlier turns are folded into it. */
    private function transcript(array $messages): string
    {
        $last = array_pop($messages);
        if (! $messages) {
            return $last['content'];
        }

        $lines = array_map(
            fn ($m) => ($m['role'] === 'assistant' ? 'Assistant: ' : 'User: ').$m['content'],
            $messages
        );

        return "Earlier in this conversation:\n".implode("\n", $lines)."\n\nNew message from the user: ".$last['content'];
    }

    /**
     * One call to POST /v1beta/interactions. If a model is busy or unavailable, the next model in
     * GEMINI_MODELS is tried; the model that answers is kept for the rest of the conversation.
     */
    private function interact(string $key, string|array $input, ?string $previous, ?string &$model, float $deadline): array
    {
        $models = $model ? [$model] : array_values(array_filter(array_map('trim', explode(',', (string) config('services.gemini.model')))));
        $last = null;
        $networkError = null;
        $networkFailures = 0;

        for ($round = 0; $round < 3; $round++) {
            foreach ($models as $m) {
                $remaining = $deadline - microtime(true);
                if ($remaining < 4) {
                    break 2; // out of time
                }

                $payload = [
                    'model'              => $m,
                    'input'              => $input,
                    'system_instruction' => $this->systemPrompt(),
                    'tools'              => $this->toolDeclarations(),
                    'generation_config'  => ['thinking_level' => 'low'],
                    'store'              => true,
                ];
                if ($previous) {
                    $payload['previous_interaction_id'] = $previous;
                }

                $http = Http::withHeaders(['x-goog-api-key' => $key])
                    ->connectTimeout((int) min(20, $remaining))
                    ->timeout((int) max(3, min((int) config('services.gemini.timeout'), floor($remaining))));
                if (config('services.gemini.force_ipv4')) {
                    $http = $http->withOptions(['force_ip_resolve' => 'v4']); // for PHP setups that hang on IPv6
                }

                try {
                    $res = $http->post('https://generativelanguage.googleapis.com/v1beta/interactions', $payload);
                } catch (\Throwable $e) {
                    // The first request after a quiet period can fail while the server wakes up; try again.
                    $networkError = $e->getMessage();
                    Log::error("Gemini request failed (round {$round}): ".$networkError);
                    if (++$networkFailures >= 2) {
                        break 2; // two failed connections in a row: stop, so the user is not kept waiting
                    }
                    sleep(1);
                    continue;
                }
                $networkError = null;
                $networkFailures = 0;

                if ($res->successful()) {
                    $model = $m;
                    return $res->json();
                }

                $last = $res;
                Log::warning("Gemini {$m}: HTTP {$res->status()} ".$res->body());
                if (! in_array($res->status(), [404, 429, 500, 502, 503, 504], true)) {
                    break 2; // a real error (bad key, bad request): another model will not help
                }
            }
            if ($round === 0 && $deadline - microtime(true) > 10) {
                sleep(2);
            }
        }

        if ($last === null) {
            $slow = $networkError === null || str_contains($networkError, 'timed out') || str_contains($networkError, 'cURL error 28');
            throw new RuntimeException(
                $slow
                    ? 'The assistant took too long to answer. Please try again, or ask a shorter question.'
                    : 'Cannot reach Google AI from the server.'.$this->detail((string) $networkError),
                503
            );
        }

        $status = $last->status();
        $google = $last->json('error.message') ?? $last->body();
        $detail = $this->detail("[{$status}] {$google}");

        if ($status === 429 || $status >= 500) {
            throw new RuntimeException('The assistant is busy right now. Try again in a moment.'.$detail, 503);
        }
        if ($status === 404) {
            throw new RuntimeException('That AI model is not available. Change GEMINI_MODEL in .env.'.$detail, 502);
        }
        $keyProblem = in_array($status, [401, 403], true) || str_contains((string) $google, 'API key');
        throw new RuntimeException(($keyProblem ? 'Check the Gemini API key in .env.' : 'The AI request was rejected.').$detail, 502);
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
{$this->scopeRules()}
Use search_books to find books, get_book_details for one book, compare_books to compare 2 to 4 books,
list_categories for genres, my_library for the user's saved books, and save_to_library when the user asks to save a book.
save_to_library only proposes the save; tell the user to press Confirm. Never claim a book was saved.
If a search finds nothing, say so and try one broader search before giving up.
Be brief: short sentences, mention book titles and authors, plain text without markdown tables.
Available categories: {$categories}.
{$this->userLine()}
TXT;
    }

    private function scopeRules(): string
    {
        return AgentScope::promptRules();
    }

    private function userLine(): string
    {
        return $this->user
            ? 'The user is signed in as a member and has a personal library.'
            : 'The user is a guest. Guests cannot save books; suggest logging in if they ask to save.';
    }

    private function toolDeclarations(): array
    {
        $tools = [
            [
                'name' => 'search_books',
                'description' => 'Search the catalog by words in the title, author, category or description.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'query'    => ['type' => 'string', 'description' => 'Keywords, e.g. "sea adventure" or "Austen".'],
                    'category' => ['type' => 'string', 'description' => 'Exact category name (optional).'],
                    'limit'    => ['type' => 'integer', 'description' => 'Max results, default 5, max 10.'],
                ]],
            ],
            [
                'name' => 'get_book_details',
                'description' => 'Get full details of one book by its id.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'book_id' => ['type' => 'integer'],
                ], 'required' => ['book_id']],
            ],
            [
                'name' => 'compare_books',
                'description' => 'Get side-by-side details for 2 to 4 books by id.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'book_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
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
                'description' => "Propose saving a book to the user's library. The user must confirm in the app.",
                'parameters' => ['type' => 'object', 'properties' => [
                    'book_id' => ['type' => 'integer'],
                ], 'required' => ['book_id']],
            ],
        ];

        return array_map(fn ($t) => ['type' => 'function'] + $t, $tools);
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
        if ($this->user->needsEmailConfirmation()) {
            return ['error' => 'The user must confirm their email before saving books. Tell them to check their inbox.'];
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