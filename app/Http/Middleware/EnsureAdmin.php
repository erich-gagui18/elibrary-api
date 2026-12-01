<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdmin
{
    /** Lets only accounts whose `role` is "admin" through; everyone else gets 403. */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ($user->role ?? 'member') !== 'admin') {
            return response()->json(['message' => 'Administrators only.'], 403);
        }

        return $next($request);
    }
}
