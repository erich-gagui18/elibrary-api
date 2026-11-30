<?php

namespace App\Http\Controllers;

use App\Models\GuestSession;
use App\Services\LibraryAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class AgentController extends Controller
{
    /**
     * POST /api/agent/chat  { messages: [{ role: user|assistant, content }] }
     * Members (Bearer) and guests (X-Guest-Token) may chat; only members can save books.
     */
    public function chat(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');

        if (! $user) {
            $token = $request->header('X-Guest-Token');
            if (! $token || ! GuestSession::where('token', $token)->exists()) {
                return response()->json(['message' => 'Start a guest session or log in to use the assistant.'], 401);
            }
        }

        $data = $request->validate([
            'messages'           => ['required', 'array', 'min:1', 'max:20'],
            'messages.*.role'    => ['required', 'in:user,assistant'],
            'messages.*.content' => ['required', 'string', 'max:2000'],
        ]);

        if (end($data['messages'])['role'] !== 'user') {
            return response()->json(['message' => 'The last message must be from the user.'], 422);
        }

        try {
            return response()->json((new LibraryAgent($user))->chat($data['messages']));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 502);
        }
    }
}
