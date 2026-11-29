<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureDatabaseConnectedMiddleware
{
    /**
     * Retry transient MySQL connection refusals (SQLSTATE 2002/2006)
     * common on shared hosting (InfinityFree) before session/auth queries run.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $maxAttempts = 3;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                DB::connection()->getPdo();
                break;
            } catch (\Throwable $e) {
                $msg = $e->getMessage();
                $isTransient = str_contains($msg, '2002')
                    || str_contains($msg, '2006')
                    || str_contains($msg, 'Connection refused')
                    || str_contains($msg, 'server has gone away');

                if (!$isTransient || $attempt >= $maxAttempts) {
                    break;
                }

                DB::purge();
                usleep($attempt * 250000); // 250ms, 500ms backoff
            }
        }

        return $next($request);
    }
}
