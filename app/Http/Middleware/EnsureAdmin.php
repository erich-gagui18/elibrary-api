<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Lets only users whose role is "admin" through. Use after auth:sanctum. */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (($request->user()?->role ?? 'member') !== 'admin') {
            return response()->json(['message' => 'Administrators only.'], 403);
        }

        return $next($request);
    }
}
