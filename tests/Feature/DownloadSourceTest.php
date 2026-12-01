<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Download;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DownloadSourceTest extends TestCase
{
    use RefreshDatabase;

    private function book(): Book
    {
        return Book::create([
            'gutenberg_id' => 5, 'title' => 'Test Book', 'author' => 'A', 'category' => 'Fiction',
            'file_url' => 'https://www.gutenberg.org/ebooks/5.epub3.images',
        ]);
    }

    private function guestHeaders(): array
    {
        return ['X-Guest-Token' => $this->postJson('/api/guest/start')->json('token')];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['elibrary.verify_download_url' => true, 'elibrary.gutenberg_mirrors' => ['https://mirror.test']]);
    }

    public function test_falls_back_to_a_mirror_when_gutenberg_is_down(): void
    {
        Http::fake([
            'www.gutenberg.org/*'                               => Http::response('maintenance', 503),
            'mirror.test/cache/epub/5/pg5-images-3.epub'        => Http::response('', 200),
            '*'                                                 => Http::response('', 404),
        ]);
        $book = $this->book();

        $this->withHeaders($this->guestHeaders())
            ->getJson("/api/books/{$book->id}/download")
            ->assertOk()
            ->assertJsonPath('download_url', 'https://mirror.test/cache/epub/5/pg5-images-3.epub')
            ->assertJsonPath('used', 1);
    }

    public function test_uses_the_main_address_when_it_works(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $book = $this->book();

        $this->withHeaders($this->guestHeaders())
            ->getJson("/api/books/{$book->id}/download")
            ->assertOk()
            ->assertJsonPath('download_url', 'https://www.gutenberg.org/ebooks/5.epub3.images');
    }

    public function test_nothing_is_counted_when_no_source_answers(): void
    {
        Http::fake(['*' => Http::response('maintenance', 503)]);
        $book = $this->book();

        $this->withHeaders($this->guestHeaders())
            ->getJson("/api/books/{$book->id}/download")
            ->assertStatus(503);

        $this->assertSame(0, Download::count());
    }
}
