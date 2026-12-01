<?php

namespace Tests\Feature;

use App\Models\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookTitleTest extends TestCase
{
    use RefreshDatabase;

    private function make(string $title): Book
    {
        return Book::create([
            'gutenberg_id' => random_int(1, 99999), 'title' => $title, 'author' => 'A',
            'category' => 'History & Biography', 'file_url' => 'https://example.com/x.epub',
        ])->fresh();
    }

    public function test_catalog_record_markers_are_removed_from_titles(): void
    {
        $this->assertSame(
            '1066 and all that: A memorable history of England',
            $this->make('1066 and all that : $b A memorable history of England')->title
        );
        $this->assertSame('Dracula', $this->make('Dracula')->title);
        $this->assertSame('Costs $5 a day', $this->make('Costs $5 a day')->title);
    }
}
