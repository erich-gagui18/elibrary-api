<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmailConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private function unconfirmed(): User
    {
        $u = User::factory()->create(['email' => 'new@example.com']);
        $u->forceFill(['email_verified_at' => null])->save();
        return $u;
    }

    private function book(): Book
    {
        return Book::create(['title' => 'A', 'author' => 'B', 'category' => 'Fiction', 'file_url' => 'https://example.com/a.epub']);
    }

    public function test_new_registration_starts_unconfirmed(): void
    {
        $this->postJson('/api/register', [
            'name' => 'N', 'email' => 'n@example.com', 'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertCreated()->assertJsonPath('user.email_verified', false);
    }

    public function test_firebase_confirmation_marks_the_user_verified(): void
    {
        config(['services.firebase.api_key' => 'k']);
        Http::fake(['identitytoolkit.googleapis.com/*' => Http::response(['users' => [['email' => 'NEW@example.com', 'emailVerified' => true]]])]);
        $user = $this->unconfirmed();

        $this->actingAs($user, 'sanctum')->postJson('/api/auth/verify-email', ['id_token' => 'abc'])
            ->assertOk()->assertJsonPath('user.email_verified', true);
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_rejects_unconfirmed_or_mismatched_firebase_accounts(): void
    {
        config(['services.firebase.api_key' => 'k']);
        $user = $this->unconfirmed();

        Http::fake(['identitytoolkit.googleapis.com/*' => Http::response(['users' => [['email' => 'new@example.com', 'emailVerified' => false]]])]);
        $this->actingAs($user, 'sanctum')->postJson('/api/auth/verify-email', ['id_token' => 'abc'])
            ->assertStatus(422)->assertJsonPath('code', 'not_confirmed');

        Http::fake(['identitytoolkit.googleapis.com/*' => Http::response(['users' => [['email' => 'other@example.com', 'emailVerified' => true]]])]);
        $this->actingAs($user, 'sanctum')->postJson('/api/auth/verify-email', ['id_token' => 'abc'])->assertStatus(422);

        Http::fake(['identitytoolkit.googleapis.com/*' => Http::response(['error' => ['message' => 'INVALID_ID_TOKEN']], 400)]);
        $this->actingAs($user, 'sanctum')->postJson('/api/auth/verify-email', ['id_token' => 'bad'])->assertStatus(422);

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_unconfirmed_member_is_blocked_only_while_the_switch_is_on(): void
    {
        $user = $this->unconfirmed();
        $book = $this->book();

        config(['elibrary.require_email_verification' => false]);
        $this->actingAs($user, 'sanctum')->postJson('/api/library', ['book_id' => $book->id])->assertCreated();

        config(['elibrary.require_email_verification' => true]);
        $other = $this->book();
        $this->actingAs($user, 'sanctum')->postJson('/api/library', ['book_id' => $other->id])
            ->assertForbidden()->assertJsonPath('code', 'email_unconfirmed');
        $this->actingAs($user, 'sanctum')->getJson("/api/books/{$book->id}/download")
            ->assertForbidden()->assertJsonPath('code', 'email_unconfirmed');
        $this->actingAs($user, 'sanctum')->getJson('/api/library')->assertOk(); // reading is still allowed
    }

    public function test_confirmed_members_and_admins_are_never_blocked(): void
    {
        config(['elibrary.require_email_verification' => true]);
        $book = $this->book();

        $confirmed = User::factory()->create();
        $this->actingAs($confirmed, 'sanctum')->postJson('/api/library', ['book_id' => $book->id])->assertCreated();

        $admin = $this->unconfirmed();
        $admin->forceFill(['role' => 'admin'])->save();
        $this->actingAs($admin, 'sanctum')->postJson('/api/library', ['book_id' => $book->id])->assertCreated();
    }
}
