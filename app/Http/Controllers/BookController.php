<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Services\BookReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class BookController extends Controller
{
    /** GET /api/books?q=&category=&author=&per_page= */
    public function index(Request $request): JsonResponse
    {
        $query = Book::query();

        if ($search = trim((string) $request->query('q', ''))) {
            $query->where(function ($w) use ($search) {
                $w->where('title', 'like', "%{$search}%")
                  ->orWhere('author', 'like', "%{$search}%");
            });
        }
        if ($category = $request->query('category')) {
            $query->where('category', $category);
        }
        if ($author = $request->query('author')) {
            $query->where('author', 'like', "%{$author}%");
        }

        $perPage = max(1, min((int) $request->query('per_page', 20), 100));

        return response()->json($query->orderBy('title')->paginate($perPage));
    }

    /** GET /api/books/{book} */
    public function show(Book $book): JsonResponse
    {
        return response()->json($book);
    }

    /**
     * GET /api/books/{book}/read?page=1&chars=3000
     * Reading in the app is not a download, so it does not use up the download limit.
     */
    public function read(Request $request, Book $book, BookReader $reader): JsonResponse
    {
        $page = max(1, (int) $request->query('page', 1));
        $chars = max(1000, min((int) $request->query('chars', 3000), 8000));

        try {
            return response()->json($reader->page($book, $page, $chars));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 502);
        }
    }

    /**
     * GET /api/books/{book}/text : the whole cleaned book, for building the PDF in the app.
     * Like reading, it does not count as a download (the download endpoint does the counting).
     */
    public function text(Book $book, BookReader $reader): JsonResponse
    {
        try {
            return response()->json($reader->full($book));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 502);
        }
    }

    /** GET /api/categories */
    public function categories(): JsonResponse
    {
        $rows = Book::query()
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->orderBy('category')
            ->get();

        return response()->json($rows);
    }
}
