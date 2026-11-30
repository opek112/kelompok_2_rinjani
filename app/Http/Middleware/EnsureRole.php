<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        if (! $request->user() || ! in_array($request->user()->peran, $roles, true)) {
            if ($request->is('api/*')) {
                $status = $request->user() === null ? 401 : 403;

                return response()->json([
                    'success' => false,
                    'message' => $status === 401
                        ? 'Unauthenticated.'
                        : 'Anda tidak memiliki akses ke endpoint ini.',
                    'errors' => (object) [],
                ], $status);
            }

            abort(403, 'Anda tidak memiliki akses ke halaman ini.');
        }

        return $next($request);
    }
}
