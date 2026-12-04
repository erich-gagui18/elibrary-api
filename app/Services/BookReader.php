<?php

namespace App\Services;

use App\Models\Book;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Serves a book's text one page at a time so the apps can read it in place.
 * The plain text comes from Project Gutenberg once, is cleaned, and is cached,
 * so later reads work even if Gutenberg is slow or down.
 */
class BookReader
{
    /** Gutenberg plain-text locations, tried in order. */
    private function sources(int $id): array
    {
        $urls = [
            "https://www.gutenberg.org/cache/epub/{$id}/pg{$id}.txt",
            "https://www.gutenberg.org/ebooks/{$id}.txt.utf-8",
        ];

        // Mirrors store a book under its digits except the last one, e.g. 1342 -> /1/3/4/1342/.
        $folder = $id < 10 ? '0' : implode('/', str_split(substr((string) $id, 0, -1)));
        foreach (config('elibrary.gutenberg_mirrors') as $host) {
            foreach (["{$id}-0.txt", "{$id}.txt", "{$id}-8.txt"] as $file) {
                $urls[] = rtrim($host, '/')."/{$folder}/{$id}/{$file}";
            }
        }

        return $urls;
    }

    /** @return array{title: string, author: string, page: int, total_pages: int, text: string} */
    public function page(Book $book, int $page, int $chars): array
    {
        $pages = $this->paginate($this->markHeadings($this->text($book)), $chars);
        $total = count($pages);
        $page = max(1, min($page, $total));

        return [
            'title'       => $book->title,
            'author'      => $book->author,
            'page'        => $page,
            'total_pages' => $total,
            'text'        => $pages[$page - 1],
        ];
    }

    /**
     * The whole book as one text. The apps build the downloadable PDF from this, and the reader
     * shows the same text (same headings, same paragraphs), so both are the same copy.
     *
     * @return array{title: string, author: string, text: string}
     */
    public function full(Book $book): array
    {
        return [
            'title'  => $book->title,
            'author' => $book->author,
            'text'   => $this->markHeadings($this->text($book)),
        ];
    }

    private function text(Book $book): string
    {
        if (! $book->gutenberg_id) {
            throw new RuntimeException('This book has no readable text.', 404);
        }

        // Cached in the cache store (the database table on a server whose disk is not durable).
        $cacheKey = "gutenberg:text:{$book->gutenberg_id}";
        if (($cached = Cache::get($cacheKey)) !== null) {
            return $cached;
        }

        $why = [];
        foreach ($this->sources($book->gutenberg_id) as $url) {
            try {
                $res = Http::timeout(30)->withHeaders(['User-Agent' => 'ELibraryApp/1.0 (student project)'])->get($url);
            } catch (\Throwable $e) {
                $why[] = $e->getMessage();
                Log::warning("Reader: {$url} failed: ".$e->getMessage());
                continue;
            }
            if ($res->successful() && strlen($res->body()) > 500) {
                $clean = $this->clean($res->body());
                Cache::forever($cacheKey, $clean);
                return $clean;
            }
            $why[] = "HTTP {$res->status()} from {$url}";
            Log::warning("Reader: HTTP {$res->status()} from {$url}");
        }

        $detail = config('app.debug') ? ' (Details: '.mb_substr(implode(' | ', $why), 0, 300).')' : '';
        throw new RuntimeException('The book text is unavailable right now. Project Gutenberg may be busy. Try again later.'.$detail, 503);
    }

    /** Drops the Gutenberg license header/footer and un-wraps hard-wrapped lines. */
    private function clean(string $raw): string
    {
        $t = str_replace(["\r\n", "\r", "\xEF\xBB\xBF"], ["\n", "\n", ''], $raw);

        if (preg_match('/\*\*\* ?START OF (THE|THIS) PROJECT GUTENBERG[^\n]*\n/i', $t, $m, PREG_OFFSET_CAPTURE)) {
            $t = substr($t, $m[0][1] + strlen($m[0][0]));
        }
        if (preg_match('/\*\*\* ?END OF (THE|THIS) PROJECT GUTENBERG/i', $t, $m, PREG_OFFSET_CAPTURE)) {
            $t = substr($t, 0, $m[0][1]);
        }

        $paragraphs = preg_split('/\n{2,}/', trim($t));
        $paragraphs = array_map(fn ($p) => trim(preg_replace('/\s*\n\s*/', ' ', $p)), $paragraphs);

        return implode("\n\n", array_filter($paragraphs, fn ($p) => $p !== ''));
    }

    /**
     * Marks chapter-style headings with a leading "# " (the apps draw them bigger and centered).
     * Done when the text is served, so text that is already cached keeps working unchanged.
     */
    private function markHeadings(string $text): string
    {
        $out = [];
        foreach (explode("\n\n", $text) as $p) {
            $out[] = $this->looksLikeHeading($p) ? '# '.$p : $p;
        }

        return implode("\n\n", $out);
    }

    private function looksLikeHeading(string $p): bool
    {
        $len = mb_strlen($p);
        if ($len < 2 || $len > 80) {
            return false;
        }
        // "Chapter I", "STAVE ONE.", "Part Two" ... but not a short ordinary sentence that starts that way.
        if (preg_match('/^(chapter|stave|book|part|act|scene|canto|section|volume|letter|preface|prologue|epilogue|introduction|appendix|contents)\b/i', $p)
            && ! preg_match('/[a-z]{3,}[.!?]\s+[A-Z]/', $p)) {
            return true;
        }
        if (preg_match('/^[IVXLCDM]+\.?$/', $p)) { // a bare roman numeral
            return true;
        }
        // ALL CAPS lines such as "A CHRISTMAS CAROL" or "MARLEY'S GHOST."
        $letters = preg_replace('/[^\p{L}]/u', '', $p);

        return mb_strlen($letters) >= 3
            && $p === mb_strtoupper($p)
            && ! preg_match('/[!?,;:]$/', $p);
    }

    /** @return string[] */
    private function paginate(string $text, int $chars): array
    {
        $pages = [];
        $current = '';
        foreach (explode("\n\n", $text) as $p) {
            if ($current !== '' && mb_strlen($current) + mb_strlen($p) > $chars) {
                $pages[] = $current;
                $current = '';
            }
            $current .= ($current === '' ? '' : "\n\n").$p;
        }
        if ($current !== '') {
            $pages[] = $current;
        }

        return $pages ?: [''];
    }
}
