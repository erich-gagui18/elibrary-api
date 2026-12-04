<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Download;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->forceFill(['role' => 'admin'])->save();
        return $u;
    }

    private function book(string $title = 'Alpha'): Book
    {
        return Book::create(['title' => $title, 'author' => 'A', 'category' => 'Fiction', 'file_url' => 'https://example.com/a.epub']);
    }

    public function test_guests_and_members_cannot_open_the_admin_api(): void
    {
        $this->getJson('/api/admin/stats')->assertUnauthorized();

        $member = User::factory()->create();
        $this->actingAs($member, 'sanctum')->getJson('/api/admin/stats')->assertForbidden();
        $this->actingAs($member, 'sanctum')->getJson('/api/admin/users')->assertForbidden();
    }

    public function test_admin_sees_analytics(): void
    {
        $admin = $this->admin();
        $book = $this->book();
        Download::create(['user_id' => $admin->id, 'book_id' => $book->id]);
        Download::create(['book_id' => $book->id]); // a guest download

        $res = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/stats')->assertOk();

        $res->assertJsonPath('totals.downloads', 2);
        $res->assertJsonPath('totals.downloads_member', 1);
        $res->assertJsonPath('totals.downloads_guest', 1);
        $res->assertJsonPath('totals.books', 1);
        $res->assertJsonPath('top_books.0.title', 'Alpha');
        $res->assertJsonPath('top_books.0.downloads', 2);
        $this->assertCount(14, $res->json('downloads_per_day'));
        $this->assertSame(2, $res->json('downloads_per_day.13.downloads')); // today
    }

    public function test_admin_manages_users_but_not_themselves(): void
    {
        $admin = $this->admin();
        $member = User::factory()->create();

        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users')->assertOk()->assertJsonPath('total', 2);

        $this->actingAs($admin, 'sanctum')->patchJson("/api/admin/users/{$member->id}/role", ['role' => 'admin'])
            ->assertOk()->assertJsonPath('role', 'admin');
        $this->assertSame('admin', $member->fresh()->role);

        $this->actingAs($admin, 'sanctum')->patchJson("/api/admin/users/{$admin->id}/role", ['role' => 'member'])->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/users/{$admin->id}")->assertStatus(422);

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/users/{$member->id}")->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $member->id]);
    }

    public function test_admin_can_add_edit_and_delete_books(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/books', ['title' => ''])->assertStatus(422);

        $id = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/books', [
            'title' => 'New Book', 'author' => 'Me', 'category' => 'Poetry', 'file_url' => 'https://example.com/n.epub',
        ])->assertCreated()->json('id');

        $this->actingAs($admin, 'sanctum')->putJson("/api/admin/books/{$id}", [
            'title' => 'Renamed', 'author' => 'Me', 'category' => 'Poetry', 'file_url' => 'https://example.com/n.epub',
        ])->assertOk()->assertJsonPath('title', 'Renamed');

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/books/{$id}")->assertOk();
        $this->assertDatabaseMissing('books', ['id' => $id]);
    }

    public function test_register_cannot_grant_admin(): void
    {
        $this->postJson('/api/register', [
            'name' => 'Sneaky', 'email' => 's@example.com', 'password' => 'password123',
            'password_confirmation' => 'password123', 'role' => 'admin',
        ])->assertCreated()->assertJsonPath('user.role', 'member');
    }
}
