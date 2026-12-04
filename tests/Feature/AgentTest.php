<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\LibraryItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AgentTest extends TestCase
{
    use RefreshDatabase;

    private function book(string $title = 'Dracula'): Book
    {
        return Book::create([
            'gutenberg_id' => random_int(1, 99999), 'title' => $title, 'author' => 'Bram Stoker',
            'category' => 'Horror', 'description' => 'A vampire novel.', 'file_url' => 'https://example.com/d.epub',
        ]);
    }

    private function toolCall(string $name, array $args): array
    {
        return ['id' => 'int_1', 'status' => 'requires_action', 'steps' => [
            ['type' => 'function_call', 'id' => 'fc_1', 'name' => $name, 'arguments' => $args],
        ]];
    }

    private function textReply(string $t): array
    {
        return ['id' => 'int_2', 'status' => 'completed', 'steps' => [
            ['type' => 'model_output', 'content' => [['type' => 'text', 'text' => $t]]],
        ]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Tests fake Gemini only: never call the real Groq, even if a key is in .env.
        config([
            'services.gemini.key' => 'test-key',
            'services.groq.key' => null,
            'services.ai.providers' => 'gemini',
        ]);
    }

    public function test_groq_provider_runs_a_tool_and_answers(): void
    {
        config(['services.groq.key' => 'groq-test', 'services.ai.providers' => 'groq,gemini']);
        $this->book();

        Http::fake(['api.groq.com/openai/v1/chat/completions' => Http::sequence()
            ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [[
                'id' => 'call_1', 'type' => 'function',
                'function' => ['name' => 'search_books', 'arguments' => '{"query":"vampire"}'],
            ]]]]]])
            ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Try Dracula by Bram Stoker.']]]])]);

        $token = $this->postJson('/api/guest/start')->json('token');
        $this->withHeader('X-Guest-Token', $token)
            ->postJson('/api/agent/chat', ['messages' => [['role' => 'user', 'content' => 'a vampire book?']]])
            ->assertOk()
            ->assertJsonPath('reply', 'Try Dracula by Bram Stoker.')
            ->assertJsonPath('tools.0.name', 'search_books');

        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.groq.com') && str_contains(json_encode($r->data()), 'Dracula'));
    }

    public function test_falls_back_to_gemini_when_groq_fails(): void
    {
        config(['services.groq.key' => 'groq-test', 'services.ai.providers' => 'groq,gemini', 'services.groq.budget' => 5]);

        Http::fake([
            'api.groq.com/*' => Http::response(['error' => ['message' => 'down']], 503),
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response($this->textReply('Hello from Gemini.')),
        ]);

        $token = $this->postJson('/api/guest/start')->json('token');
        $this->withHeader('X-Guest-Token', $token)
            ->postJson('/api/agent/chat', ['messages' => [['role' => 'user', 'content' => 'hi']]])
            ->assertOk()->assertJsonPath('reply', 'Hello from Gemini.');
    }

    public function test_guest_chat_runs_a_real_search_tool(): void
    {
        $this->book();
        Http::fake(['generativelanguage.googleapis.com/v1beta/interactions' => Http::sequence()
            ->push($this->toolCall('search_books', ['query' => 'vampire']))
            ->push($this->textReply('Try Dracula by Bram Stoker.'))]);

        $token = $this->postJson('/api/guest/start')->json('token');
        $res = $this->withHeader('X-Guest-Token', $token)
            ->postJson('/api/agent/chat', ['messages' => [['role' => 'user', 'content' => 'a vampire book?']]]);

        $res->assertOk()->assertJsonPath('reply', 'Try Dracula by Bram Stoker.')
            ->assertJsonPath('tools.0.name', 'search_books');

        // The tool result sent back to the model contained the real book.
        Http::assertSent(fn ($r) => str_contains(json_encode($r->data()), 'Dracula')
            && str_contains(json_encode($r->data()), 'function_result'));
    }

    public function test_member_save_is_only_proposed_never_written(): void
    {
        $user = User::factory()->create();
        $book = $this->book();
        Http::fake(['generativelanguage.googleapis.com/v1beta/interactions' => Http::sequence()
            ->push($this->toolCall('save_to_library', ['book_id' => $book->id]))
            ->push($this->textReply('Press Confirm to save it.'))]);

        $res = $this->actingAs($user, 'sanctum')
            ->postJson('/api/agent/chat', ['messages' => [['role' => 'user', 'content' => 'save Dracula']]]);

        $res->assertOk()->assertJsonPath('actions.0.type', 'save_to_library')
            ->assertJsonPath('actions.0.book_id', $book->id);
        $this->assertSame(0, LibraryItem::count());
    }

    public function test_guest_cannot_get_a_save_proposal(): void
    {
        $book = $this->book();
        Http::fake(['generativelanguage.googleapis.com/v1beta/interactions' => Http::sequence()
            ->push($this->toolCall('save_to_library', ['book_id' => $book->id]))
            ->push($this->textReply('Please log in first.'))]);

        $token = $this->postJson('/api/guest/start')->json('token');
        $this->withHeader('X-Guest-Token', $token)
            ->postJson('/api/agent/chat', ['messages' => [['role' => 'user', 'content' => 'save it']]])
            ->assertOk()->assertJsonCount(0, 'actions');
    }

    public function test_requires_guest_session_or_login(): void
    {
        $this->postJson('/api/agent/chat', ['messages' => [['role' => 'user', 'content' => 'hi']]])->assertStatus(401);
    }

    public function test_busy_model_returns_friendly_503(): void
    {
        Http::fake(['generativelanguage.googleapis.com/v1beta/interactions' => Http::response([], 429)]);
        $token = $this->postJson('/api/guest/start')->json('token');

        $this->withHeader('X-Guest-Token', $token)
            ->postJson('/api/agent/chat', ['messages' => [['role' => 'user', 'content' => 'hi']]])
            ->assertStatus(503)->assertJsonPath('message', 'The assistant is busy right now. Try again in a moment.');
    }
}