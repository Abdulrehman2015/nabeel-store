<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (!auth()->check()) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Your session has expired. Please log in again.',
                    'login_url' => route('login'),
                ], 401);
            }

            return redirect()->route('login')->with('error', 'Please log in with your administrative credentials.');
        }

        if (!auth()->user()->isStaff()) {
            abort(403, 'Unauthorized. Access is restricted to store administrators and staff.');
        }

        if (!auth()->user()->is_active) {
            auth()->logout();

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Your administrative account has been deactivated.',
                    'login_url' => route('login'),
                ], 403);
            }

            return redirect()->route('login')->with('error', 'Your administrative account has been deactivated.');
        }

        return $next($request);
    }
}

