<?php

namespace App\Http\Controllers;

use App\Models\AgentLog;
use App\Models\GuestSession;
use App\Models\User;
use App\Services\AgentScope;
use App\Services\AgentUsage;
use App\Services\LibraryAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class AgentController extends Controller
{
    /**
     * POST /api/agent/chat  { messages: [{ role: user|assistant, content }] }
     * Members (Bearer) and guests (X-Guest-Token) may chat; only members can save books.
     *
     * Rules enforced here, on the server:
     *  - daily question limit: guest 5, member 30, admin 100 (config/elibrary.php, AgentUsage)
     *  - scope: only the book catalog (AgentScope); anything else gets a fixed refusal
     */
    public function chat(Request $request): JsonResponse
    {
        [$user, $guest, $error] = $this->caller($request);
        if ($error) {
            return $error;
        }

        $data = $request->validate([
            'messages'           => ['required', 'array', 'min:1', 'max:20'],
            'messages.*.role'    => ['required', 'in:user,assistant'],
            'messages.*.content' => ['required', 'string', 'max:2000'],
        ]);

        $last = end($data['messages']);
        if ($last['role'] !== 'user') {
            return response()->json(['message' => 'The last message must be from the user.'], 422);
        }

        $maxChars = (int) config('elibrary.ai.max_question_chars');
        if ($maxChars > 0 && mb_strlen($last['content']) > $maxChars) {
            return response()->json(['message' => "Keep your question under {$maxChars} characters."], 422);
        }

        $usage = new AgentUsage($user, $guest, $request->ip());

        // 1. Daily limit: refuse before spending any AI call.
        if ($usage->exceeded()) {
            return $this->limitReached($usage);
        }

        // 2. Reserve this question's slot first, so several requests sent at once cannot slip past the limit.
        $log = AgentLog::create([
            'user_id'          => $user?->id,
            'guest_session_id' => $guest?->id,
            'ip'               => $request->ip(),
            'is_guest'         => $user === null,
        ]);
        if ($usage->overLimit()) {
            $log->delete();

            return $this->limitReached($usage);
        }

        // 3. Scope pre-filter: obvious "ignore your rules" attempts never reach the model.
        if (AgentScope::looksLikeInjection($last['content'])) {
            $log->update(['out_of_scope' => true]);

            return $this->answer($usage, [
                'reply' => AgentScope::REFUSAL, 'actions' => [], 'tools' => [], 'out_of_scope' => true,
            ]);
        }

        // 4. Ask the assistant (its prompt and a post-check keep it inside the catalog).
        try {
            $result = (new LibraryAgent($user))->chat($data['messages']);
            $this->finish($log, $result);

            return $this->answer($usage, $result);
        } catch (RuntimeException $e) {
            // The AI service failed: this question does not use up the person's daily limit.
            $log->update(['failed' => true]);

            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 502);
        } catch (\Throwable $e) {
            $log->update(['failed' => true]); // an unexpected error must not cost the person a question
            throw $e;
        }
    }

    /** GET /api/agent/usage: how many questions are left today (the apps show this next to the chat box). */
    public function usage(Request $request): JsonResponse
    {
        [$user, $guest, $error] = $this->caller($request);
        if ($error) {
            return $error;
        }

        return response()->json((new AgentUsage($user, $guest, $request->ip()))->status());
    }

    /** @return array{0: ?User, 1: ?GuestSession, 2: ?JsonResponse} */
    private function caller(Request $request): array
    {
        $user = $request->user('sanctum');
        if ($user) {
            return [$user, null, null];
        }

        $token = $request->header('X-Guest-Token');
        $guest = $token ? GuestSession::where('token', $token)->first() : null;
        if (! $guest) {
            return [null, null, response()->json(['message' => 'Start a guest session or log in to use the assistant.'], 401)];
        }

        return [null, $guest, null];
    }

    private function answer(AgentUsage $usage, array $result): JsonResponse
    {
        return response()->json($result + ['usage' => $usage->status()]);
    }

    private function limitReached(AgentUsage $usage): JsonResponse
    {
        $status = $usage->status();

        return response()->json([
            'message'   => $usage->limitMessage(),
            'code'      => 'daily_limit',
            'tier'      => $status['tier'],
            'limit'     => $status['limit'],
            'used'      => $status['used'],
            'remaining' => 0,
            'resets_at' => $status['resets_at'],
        ], 429)->header('Retry-After', (string) $usage->secondsUntilReset());
    }

    /** Fills in the usage log row that was reserved for this question (also feeds the admin dashboard). */
    private function finish(AgentLog $log, array $result): void
    {
        try {
            $names = array_values(array_filter(array_map(
                fn ($t) => is_array($t) ? ($t['name'] ?? null) : null,
                $result['tools'] ?? []
            )));

            $log->update([
                'tool_count'   => min(count($names), 255),
                'tools'        => $names ? substr(implode(',', $names), 0, 255) : null,
                'out_of_scope' => (bool) ($result['out_of_scope'] ?? false),
            ]);
        } catch (\Throwable $e) {
            report($e); // logging must never break a chat
        }
    }
}
