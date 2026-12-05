<?php

namespace Tests\Feature;

use App\Models\Bookmark;
use App\Models\Book;
use App\Models\Download;
use App\Models\LibraryItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookmarkAccountTest extends TestCase
{
    use RefreshDatabase;

    private function book(string $title = 'Dracula'): Book
    {
        return Book::create([
            'gutenberg_id' => random_int(1, 99999), 'title' => $title, 'author' => 'Bram Stoker',
            'category' => 'Horror', 'file_url' => 'https://example.com/d.epub',
        ]);
    }

    public function test_bookmarks_need_a_login(): void
    {
        $this->getJson('/api/bookmarks')->assertStatus(401);
        $this->postJson('/api/books/'.$this->book()->id.'/bookmarks', ['page' => 2])->assertStatus(401);
        $this->getJson('/api/account/summary')->assertStatus(401);
    }

    public function test_member_adds_lists_and_removes_bookmarks(): void
    {
        $user = User::factory()->create();
        $book = $this->book();

        $created = $this->actingAs($user, 'sanctum')
            ->postJson("/api/books/{$book->id}/bookmarks", ['page' => 3, 'label' => 'Marley was dead'])
            ->assertCreated()
            ->assertJsonPath('page', 3);

        // the same page again updates instead of duplicating
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/books/{$book->id}/bookmarks", ['page' => 3])
            ->assertOk()
            ->assertJsonPath('label', 'Marley was dead');
        $this->actingAs($user, 'sanctum')->postJson("/api/books/{$book->id}/bookmarks", ['page' => 1])->assertCreated();

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/books/{$book->id}/bookmarks")
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.page', 1); // ordered by page

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/bookmarks')
            ->assertOk()
            ->assertJsonPath('0.book.title', 'Dracula');

        $this->actingAs($user, 'sanctum')->deleteJson('/api/bookmarks/'.$created->json('id'))->assertOk();
        $this->assertSame(1, Bookmark::count());
    }

    public function test_members_cannot_touch_each_others_bookmarks(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $mark = Bookmark::create(['user_id' => $owner->id, 'book_id' => $this->book()->id, 'page' => 5]);

        $this->actingAs($other, 'sanctum')->deleteJson("/api/bookmarks/{$mark->id}")->assertStatus(404);
        $this->actingAs($other, 'sanctum')->getJson('/api/bookmarks')->assertOk()->assertJsonCount(0);
        $this->assertSame(1, Bookmark::count());
    }

    public function test_bookmark_page_is_validated(): void
    {
        $user = User::factory()->create();
        $book = $this->book();

        $this->actingAs($user, 'sanctum')->postJson("/api/books/{$book->id}/bookmarks", ['page' => 0])->assertStatus(422);
        $this->actingAs($user, 'sanctum')->postJson("/api/books/{$book->id}/bookmarks", [])->assertStatus(422);
    }

    public function test_account_summary_counts_the_members_activity(): void
    {
        $user = User::factory()->create(['name' => 'Erich']);
        $book = $this->book();
        LibraryItem::create(['user_id' => $user->id, 'book_id' => $book->id, 'is_favorite' => true]);
        Download::create(['user_id' => $user->id, 'book_id' => $book->id]);
        Bookmark::create(['user_id' => $user->id, 'book_id' => $book->id, 'page' => 4]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/account/summary')
            ->assertOk()
            ->assertJsonPath('name', 'Erich')
            ->assertJsonPath('stats.saved', 1)
            ->assertJsonPath('stats.favorites', 1)
            ->assertJsonPath('stats.bookmarks', 1)
            ->assertJsonPath('stats.downloads', 1)
            ->assertJsonPath('downloads.used', 1)
            ->assertJsonPath('downloads.remaining', 9)
            ->assertJsonPath('recent_downloads.0.title', 'Dracula');
    }
}
