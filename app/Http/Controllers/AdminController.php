<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Models\Download;
use App\Models\GuestSession;
use App\Models\LibraryItem;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Admin dashboard: analytics, user management and catalog management. */
class AdminController extends Controller
{
    /** GET /api/admin/stats */
    public function stats(): JsonResponse
    {
        $days = 14;
        $from = now()->startOfDay()->subDays($days - 1);

        // Group in PHP so the same code works on MySQL/TiDB and SQLite (tests).
        $perDay = Download::where('created_at', '>=', $from)->get(['created_at'])
            ->groupBy(fn ($d) => $d->created_at->format('Y-m-d'))
            ->map->count();

        $series = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $from->copy()->addDays($i)->format('Y-m-d');
            $series[] = ['date' => $date, 'downloads' => (int) ($perDay[$date] ?? 0)];
        }

        $topBooks = Download::select('book_id', DB::raw('COUNT(*) as total'))
            ->groupBy('book_id')->orderByDesc('total')->limit(8)->with('book:id,title,author')->get()
            ->map(fn ($r) => ['book_id' => $r->book_id, 'title' => $r->book?->title, 'author' => $r->book?->author, 'downloads' => (int) $r->total]);

        $byCategory = DB::table('downloads')->join('books', 'books.id', '=', 'downloads.book_id')
            ->selectRaw('books.category as category, COUNT(*) as total')
            ->groupBy('books.category')->orderByDesc('total')->limit(8)->get()
            ->map(fn ($r) => ['category' => $r->category, 'downloads' => (int) $r->total]);

        $booksPerCategory = Book::selectRaw('category, COUNT(*) as total')
            ->groupBy('category')->orderByDesc('total')->get()
            ->map(fn ($r) => ['category' => $r->category, 'books' => (int) $r->total]);

        $recent = Download::with(['book:id,title', 'user:id,name'])->latest()->limit(10)->get()
            ->map(fn ($d) => [
                'at'    => $d->created_at->toIso8601String(),
                'book'  => $d->book?->title,
                'who'   => $d->user?->name ?? 'Guest',
                'guest' => $d->user_id === null,
            ]);

        return response()->json([
            'totals' => [
                'users'            => User::count(),
                'admins'           => User::where('role', 'admin')->count(),
                'new_users_7d'     => User::where('created_at', '>=', now()->subDays(7))->count(),
                'guests'           => GuestSession::count(),
                'books'            => Book::count(),
                'categories'       => Book::distinct()->count('category'),
                'downloads'        => Download::count(),
                'downloads_today'  => Download::where('created_at', '>=', now()->startOfDay())->count(),
                'downloads_member' => Download::whereNotNull('user_id')->count(),
                'downloads_guest'  => Download::whereNull('user_id')->count(),
                'saved_books'      => LibraryItem::count(),
                'favorites'        => LibraryItem::where('is_favorite', true)->count(),
            ],
            'downloads_per_day'   => $series,
            'top_books'           => $topBooks,
            'downloads_by_category' => $byCategory,
            'books_per_category'  => $booksPerCategory,
            'recent_downloads'    => $recent,
        ]);
    }

    /** GET /api/admin/users?q= */
    public function users(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $users = User::query()
            ->withCount(['downloads', 'libraryItems'])
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%")))
            ->orderByDesc('created_at')
            ->paginate(15);

        return response()->json($users->through(fn (User $u) => [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role ?? 'member',
            'verified' => $u->email_verified_at !== null,
            'downloads' => $u->downloads_count, 'saved' => $u->library_items_count,
            'joined' => $u->created_at?->toDateString(),
        ]));
    }

    /** PATCH /api/admin/users/{user}/role  { role: member|admin } */
    public function setRole(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['role' => ['required', Rule::in(['member', 'admin'])]]);

        if ($user->id === $request->user()->id) {
            return response()->json(['message' => 'You cannot change your own role.'], 422);
        }

        $user->forceFill(['role' => $data['role']])->save();

        return response()->json(['id' => $user->id, 'role' => $user->role]);
    }

    /** DELETE /api/admin/users/{user} */
    public function deleteUser(Request $request, User $user): JsonResponse
    {
        if ($user->id === $request->user()->id) {
            return response()->json(['message' => 'You cannot delete your own account.'], 422);
        }

        $user->tokens()->delete();
        $user->delete();

        return response()->json(['message' => 'User deleted.']);
    }

    /** POST /api/admin/books */
    public function storeBook(Request $request): JsonResponse
    {
        $book = Book::create($this->validBook($request));

        return response()->json($book, 201);
    }

    /** PUT /api/admin/books/{book} */
    public function updateBook(Request $request, Book $book): JsonResponse
    {
        $book->update($this->validBook($request, $book));

        return response()->json($book);
    }

    /** DELETE /api/admin/books/{book} */
    public function deleteBook(Book $book): JsonResponse
    {
        $book->delete();

        return response()->json(['message' => 'Book deleted.']);
    }

    private function validBook(Request $request, ?Book $book = null): array
    {
        return $request->validate([
            'title'        => ['required', 'string', 'max:255'],
            'author'       => ['required', 'string', 'max:255'],
            'category'     => ['required', 'string', 'max:120'],
            'description'  => ['nullable', 'string', 'max:5000'],
            'cover_url'    => ['nullable', 'url', 'max:500'],
            'file_url'     => ['required', 'url', 'max:500'],
            'language'     => ['nullable', 'string', 'max:10'],
            'gutenberg_id' => ['nullable', 'integer', Rule::unique('books', 'gutenberg_id')->ignore($book?->id)],
        ]);
    }
}
