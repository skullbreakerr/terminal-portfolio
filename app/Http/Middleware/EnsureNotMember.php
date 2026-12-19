<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureNotMember
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user()?->loadMissing('roles');

        if ($user && $user->hasRole('MEMBER') && ! $user->hasRole('ADMIN', 'SUB_ADMIN', 'EMPLOYEE')) {
            return response()->json([
                'success' => false,
                'message' => 'Members can only access self-service member endpoints.',
            ], 403);
        }

        return $next($request);
    }
}
