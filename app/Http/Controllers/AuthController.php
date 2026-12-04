<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name'     => ['required', 'string', 'max:100'],
            'email'    => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        // The User model's 'hashed' cast (Laravel 11+) hashes this automatically.
        $user = User::create($data);
        $token = $user->createToken('api')->plainTextToken;

        return response()->json([
            'message' => 'Registration successful.',
            'user'    => $this->publicUser($user),
            'token'   => $token,
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email'    => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => 'Invalid email or password.'], 401);
        }

        return response()->json([
            'message' => 'Login successful.',
            'user'    => $this->publicUser($user),
            'token'   => $user->createToken('api')->plainTextToken,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->publicUser($request->user())]);
    }

    /**
     * POST /api/auth/verify-email  { id_token }
     * The app creates the same email in Firebase, Firebase emails the confirmation link, and once
     * the person has clicked it the app sends the Firebase ID token here. We ask Firebase whether
     * that token's account has a confirmed email, and only then mark this user as verified.
     */
    public function verifyEmail(Request $request): JsonResponse
    {
        $data = $request->validate(['id_token' => ['required', 'string', 'max:5000']]);
        $user = $request->user();

        if ($user->email_verified_at) {
            return response()->json(['message' => 'Email already confirmed.', 'user' => $this->publicUser($user)]);
        }

        $key = config('services.firebase.api_key');
        if (! $key) {
            return response()->json(['message' => 'Email confirmation is not set up on the server.'], 503);
        }

        try {
            $res = Http::timeout(15)->post(
                'https://identitytoolkit.googleapis.com/v1/accounts:lookup?key='.urlencode($key),
                ['idToken' => $data['id_token']]
            );
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Could not reach Firebase. Try again in a moment.'], 503);
        }

        if (! $res->successful()) {
            return response()->json(['message' => 'Firebase did not accept the sign-in. Log in again and retry.'], 422);
        }

        $fb = $res->json('users.0') ?? [];
        if (strtolower((string) ($fb['email'] ?? '')) !== strtolower($user->email)) {
            return response()->json(['message' => 'That Firebase account does not match your email.'], 422);
        }
        if (empty($fb['emailVerified'])) {
            return response()->json([
                'message' => 'Your email is not confirmed yet. Open the link we emailed you, then try again.',
                'code'    => 'not_confirmed',
            ], 422);
        }

        $user->forceFill(['email_verified_at' => now()])->save();

        return response()->json(['message' => 'Email confirmed.', 'user' => $this->publicUser($user)]);
    }

    private function publicUser(User $user): array
    {
        return [
            'id'             => $user->id,
            'name'           => $user->name,
            'email'          => $user->email,
            'role'           => $user->role ?? 'member',
            'email_verified' => $user->email_verified_at !== null,
            // Tells the apps whether to show the "confirm your email" banner at all.
            'verification_required' => (bool) config('elibrary.require_email_verification'),
        ];
    }
}
