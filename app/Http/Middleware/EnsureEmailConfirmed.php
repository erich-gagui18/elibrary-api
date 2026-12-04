<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Blocks members who have not confirmed their email, while REQUIRE_EMAIL_VERIFICATION is on. */
class EnsureEmailConfirmed
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->needsEmailConfirmation()) {
            return response()->json([
                'message' => 'Confirm your email first. Check your inbox for the link.',
                'code'    => 'email_unconfirmed',
            ], 403);
        }

        return $next($request);
    }
}
