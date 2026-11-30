<?php

namespace Tests\Feature;

use App\Models\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReaderTest extends TestCase
{
    use RefreshDatabase;

    private function sample(): string
    {
        $body = "The Project Gutenberg eBook of Test\n\n*** START OF THE PROJECT GUTENBERG EBOOK TEST ***\n\n";
        for ($i = 1; $i <= 40; $i++) {
            $body .= "Paragraph {$i} line one\nline two of the same paragraph. ".str_repeat('word ', 60)."\n\n";
        }
        return $body."*** END OF THE PROJECT GUTENBERG EBOOK TEST ***\n\nLicense text.";
    }

    private function book(): Book
    {
        return Book::create([
            'gutenberg_id' => 4242, 'title' => 'Test Book', 'author' => 'A. Writer',
            'category' => 'Fiction', 'file_url' => 'https://example.com/t.epub',
        ]);
    }

    public function test_reads_a_book_in_pages_and_strips_the_license(): void
    {
        Storage::fake('local');
        Http::fake(['www.gutenberg.org/*' => Http::response($this->sample())]);
        $book = $this->book();

        $first = $this->getJson("/api/books/{$book->id}/read?page=1&chars=2000")->assertOk();
        $first->assertJsonPath('page', 1);
        $this->assertGreaterThan(1, $first->json('total_pages'));
        $this->assertStringNotContainsString('GUTENBERG', $first->json('text'));
        $this->assertStringContainsString('line one line two', $first->json('text')); // un-wrapped

        $this->getJson("/api/books/{$book->id}/read?page=2&chars=2000")->assertOk()->assertJsonPath('page', 2);
        $this->getJson("/api/books/{$book->id}/read?page=9999&chars=2000")->assertOk(); // clamped to last page
    }

    public function test_second_read_uses_the_cache_not_gutenberg(): void
    {
        Storage::fake('local');
        Http::fake(['www.gutenberg.org/*' => Http::response($this->sample())]);
        $book = $this->book();

        $this->getJson("/api/books/{$book->id}/read")->assertOk();
        $this->getJson("/api/books/{$book->id}/read?page=2")->assertOk();

        Http::assertSentCount(1);
    }

    public function test_gutenberg_down_returns_friendly_503(): void
    {
        Storage::fake('local');
        Http::fake(['www.gutenberg.org/*' => Http::response('maintenance', 503)]);
        $book = $this->book();

        $this->getJson("/api/books/{$book->id}/read")->assertStatus(503);
    }
}
