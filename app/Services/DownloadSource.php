<?php

namespace App\Services;

use App\Models\Book;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Picks an EPUB link that actually works right now. Project Gutenberg's own site goes down for
 * maintenance now and then; its official mirrors keep the same generated files under
 * /cache/epub/{id}/, so they are tried next. The first address that answers wins.
 */
class DownloadSource
{
    /** @return array<int, string> addresses to try, best first */
    public function candidates(Book $book): array
    {
        $id = $book->gutenberg_id;
        $urls = [$book->file_url];

        foreach (config('elibrary.gutenberg_mirrors') as $host) {
            $host = rtrim($host, '/');
            foreach (["pg{$id}-images-3.epub", "pg{$id}-images.epub", "pg{$id}.epub"] as $file) {
                $urls[] = "{$host}/cache/epub/{$id}/{$file}";
            }
        }

        return array_slice(array_values(array_unique(array_filter($urls))), 0, 8);
    }

    /** The first working address, or null when none answers. */
    public function resolve(Book $book): ?string
    {
        if (! config('elibrary.verify_download_url')) {
            return $book->file_url;
        }

        $key = "download-url:{$book->id}";
        if ($cached = Cache::get($key)) {
            return $cached;
        }

        foreach ($this->candidates($book) as $url) {
            try {
                $res = Http::connectTimeout(4)->timeout(6)->withOptions(['allow_redirects' => true])->head($url);
                if ($res->successful()) {
                    Cache::put($key, $url, 600); // remember a working address for 10 minutes
                    return $url;
                }
            } catch (\Throwable $e) {
                // this address is unreachable; try the next one
            }
        }

        return null;
    }
}
