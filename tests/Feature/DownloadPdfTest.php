<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Download;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** A download is a PDF built by the app from /books/{id}/text; the API counts it and checks the text exists. */
class DownloadPdfTest extends TestCase
{
    use RefreshDatabase;

    private function sample(): string
    {
        $body = "The Project Gutenberg eBook of Test\n\n*** START OF THE PROJECT GUTENBERG EBOOK TEST ***\n\nA TEST BOOK\n\nCHAPTER I\n\n";
        for ($i = 1; $i <= 5; $i++) {
            $body .= "Paragraph {$i} line one\nline two. ".str_repeat('word ', 50)."\n\n";
        }

        return $body."*** END OF THE PROJECT GUTENBERG EBOOK TEST ***\n\nLicense text.";
    }

    private function book(): Book
    {
        return Book::create([
            'gutenberg_id' => 77, 'title' => 'Test Book', 'author' => 'A. Writer',
            'category' => 'Fiction', 'file_url' => 'https://example.com/t.epub',
        ]);
    }

    private function guestHeaders(): array
    {
        return ['X-Guest-Token' => $this->postJson('/api/guest/start')->json('token')];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['elibrary.verify_download_url' => true]);
    }

    public function test_download_is_authorized_as_a_pdf_and_counted(): void
    {
        Http::fake(['*' => Http::response($this->sample())]);
        $book = $this->book();

        $this->withHeaders($this->guestHeaders())
            ->getJson("/api/books/{$book->id}/download")
            ->assertOk()
            ->assertJsonPath('format', 'pdf')
            ->assertJsonPath('title', 'Test Book')
            ->assertJsonPath('used', 1);
    }

    public function test_nothing_is_counted_when_the_text_is_unavailable(): void
    {
        Http::fake(['*' => Http::response('maintenance', 503)]);
        $book = $this->book();

        $this->withHeaders($this->guestHeaders())
            ->getJson("/api/books/{$book->id}/download")
            ->assertStatus(503);

        $this->assertSame(0, Download::count());
    }

    public function test_text_endpoint_returns_the_whole_cleaned_book_with_headings_marked(): void
    {
        Http::fake(['*' => Http::response($this->sample())]);
        $book = $this->book();

        $res = $this->getJson("/api/books/{$book->id}/text")->assertOk();

        $this->assertSame('Test Book', $res->json('title'));
        $this->assertStringNotContainsString('GUTENBERG', $res->json('text'));
        $this->assertStringContainsString("# A TEST BOOK\n\n# CHAPTER I\n\nParagraph 1 line one line two.", $res->json('text'));
        $this->assertStringNotContainsString('# Paragraph', $res->json('text')); // ordinary paragraphs are not headings
    }

    public function test_reader_pages_show_the_same_headings(): void
    {
        Http::fake(['*' => Http::response($this->sample())]);
        $book = $this->book();

        $this->getJson("/api/books/{$book->id}/read?page=1&chars=8000")
            ->assertOk()
            ->assertJsonPath('page', 1);
        $this->assertStringContainsString('# CHAPTER I', $this->getJson("/api/books/{$book->id}/read?page=1&chars=8000")->json('text'));
    }
}
