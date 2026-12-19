<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminOrSubAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user()?->loadMissing('roles');

        if (! $user || ! $user->hasRole('ADMIN', 'SUB_ADMIN')) {
            return response()->json([
                'success' => false,
                'message' => 'Only Admin and Sub-admin can access this module.',
            ], 403);
        }

        return $next($request);
    }
}
