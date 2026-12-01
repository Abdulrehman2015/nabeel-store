<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminOnlyMiddleware
{
    /**
     * Handle an incoming request: ensure user is an Admin.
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

            return redirect()->route('login');
        }

        if (!auth()->user()->isAdmin()) {
            if ($request->expectsJson() || $request->isMethod('DELETE') || $request->isMethod('POST') || $request->isMethod('PUT')) {
                abort(403, 'Unauthorized. This action is restricted to store administrators.');
            }

            return redirect()->route('admin.pos.index')->with('error', 'Access denied. You do not have permission to view that administrative section.');
        }

        return $next($request);
    }
}

