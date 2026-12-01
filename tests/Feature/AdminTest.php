<?php

namespace Tests\Feature;

use App\Models\AgentLog;
use App\Models\Book;
use App\Models\Download;
use App\Models\GuestSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_stats_require_login(): void
    {
        $this->getJson('/api/admin/stats')->assertStatus(401);
    }

    public function test_members_cannot_read_stats(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member, 'sanctum')
            ->getJson('/api/admin/stats')
            ->assertStatus(403);
    }

    public function test_guests_cannot_read_stats(): void
    {
        $guest = GuestSession::create(['token' => 'guest-token-1']);

        $this->withHeader('X-Guest-Token', $guest->token)
            ->getJson('/api/admin/stats')
            ->assertStatus(401);
    }

    public function test_admin_gets_real_totals(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $member = User::factory()->create();
        $guest = GuestSession::create(['token' => 'guest-token-2']);

        $book = Book::create([
            'gutenberg_id' => 5001, 'title' => 'Treasure Island', 'author' => 'R. L. Stevenson',
            'category' => 'Adventure', 'file_url' => 'https://example.com/t.epub',
        ]);

        Download::create(['user_id' => $member->id, 'book_id' => $book->id]);
        Download::create(['guest_session_id' => $guest->id, 'book_id' => $book->id]);
        AgentLog::create(['user_id' => $member->id, 'tool_count' => 2, 'tools' => 'search_books,get_book_details']);
        AgentLog::create(['is_guest' => true, 'tool_count' => 0, 'failed' => true]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/stats')
            ->assertOk()
            ->assertJsonPath('totals.books', 1)
            ->assertJsonPath('totals.accounts', 2)
            ->assertJsonPath('totals.guest_sessions', 1)
            ->assertJsonPath('totals.downloads', 2)
            ->assertJsonPath('totals.downloads_members', 1)
            ->assertJsonPath('totals.downloads_guests', 1)
            ->assertJsonPath('top_books.0.title', 'Treasure Island')
            ->assertJsonPath('top_books.0.downloads', 2)
            ->assertJsonPath('by_category.0.category', 'Adventure')
            ->assertJsonPath('assistant.requests', 2)
            ->assertJsonPath('assistant.chained', 1)
            ->assertJsonPath('assistant.failed', 1)
            ->assertJsonPath('assistant.by_tool.0.uses', 1)
            ->assertJsonCount(14, 'downloads_per_day')
            ->assertJsonPath('downloads_per_day.13.downloads', 2)
            ->assertJsonCount(2, 'recent_downloads');
    }

    public function test_admin_make_command_changes_the_role(): void
    {
        $user = User::factory()->create(['email' => 'boss@example.com']);

        $this->artisan('admin:make', ['email' => 'boss@example.com'])->assertSuccessful();
        $this->assertSame('admin', $user->fresh()->role);

        $this->artisan('admin:make', ['email' => 'boss@example.com', '--revoke' => true])->assertSuccessful();
        $this->assertSame('member', $user->fresh()->role);

        $this->artisan('admin:make', ['email' => 'nobody@example.com'])->assertFailed();
    }
}
