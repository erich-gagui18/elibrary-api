<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Models\Bookmark;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Bookmarks for members: the same list appears on the website and in the Android app. */
class BookmarkController extends Controller
{
    private const MAX_PER_BOOK = 100;

    /** GET /api/bookmarks : every bookmark of the member, newest first (Account page). */
    public function all(Request $request): JsonResponse
    {
        $rows = Bookmark::with('book:id,title,author')
            ->where('user_id', $request->user()->id)
            ->latest()->latest('id')
            ->limit(200)
            ->get();

        return response()->json($rows->map(fn ($m) => $this->present($m, true))->values());
    }

    /** GET /api/books/{book}/bookmarks : the member's bookmarks in one book, by page. */
    public function index(Request $request, Book $book): JsonResponse
    {
        $rows = Bookmark::where('user_id', $request->user()->id)
            ->where('book_id', $book->id)
            ->orderBy('page')
            ->get();

        return response()->json($rows->map(fn ($m) => $this->present($m))->values());
    }

    /** POST /api/books/{book}/bookmarks {page, label?} : adds a bookmark (the same page twice just updates it). */
    public function store(Request $request, Book $book): JsonResponse
    {
        $data = $request->validate([
            'page'  => 'required|integer|min:1|max:100000',
            'label' => 'nullable|string|max:160',
        ]);
        $userId = $request->user()->id;

        $existing = Bookmark::where('user_id', $userId)->where('book_id', $book->id)->where('page', $data['page'])->first();
        if (! $existing && Bookmark::where('user_id', $userId)->where('book_id', $book->id)->count() >= self::MAX_PER_BOOK) {
            return response()->json(['message' => 'You can keep up to '.self::MAX_PER_BOOK.' bookmarks per book.'], 422);
        }

        $mark = Bookmark::updateOrCreate(
            ['user_id' => $userId, 'book_id' => $book->id, 'page' => $data['page']],
            ['label' => $data['label'] ?? $existing?->label],
        );

        return response()->json($this->present($mark), $mark->wasRecentlyCreated ? 201 : 200);
    }

    /** DELETE /api/bookmarks/{bookmark} : only the owner can remove it. */
    public function destroy(Request $request, Bookmark $bookmark): JsonResponse
    {
        abort_unless($bookmark->user_id === $request->user()->id, 404);
        $bookmark->delete();

        return response()->json(['message' => 'Bookmark removed.']);
    }

    private function present(Bookmark $m, bool $withBook = false): array
    {
        $out = [
            'id'         => $m->id,
            'book_id'    => $m->book_id,
            'page'       => $m->page,
            'label'      => $m->label,
            'created_at' => $m->created_at?->toIso8601String(),
        ];
        if ($withBook) {
            $out['book'] = ['id' => $m->book_id, 'title' => $m->book?->title, 'author' => $m->book?->author];
        }

        return $out;
    }
}
