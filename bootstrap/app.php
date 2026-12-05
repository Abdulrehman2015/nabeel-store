<?php

use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\EnsureCustomerEmailIsVerified;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->alias([
            'admin' => AdminMiddleware::class,
            'admin.only' => \App\Http\Middleware\AdminOnlyMiddleware::class,
            'customer.verified' => EnsureCustomerEmailIsVerified::class,
        ]);

        // Retry transient shared-hosting DB connection refusals before session/auth
        $middleware->prependToGroup('web', \App\Http\Middleware\EnsureDatabaseConnectedMiddleware::class);

        // GZIP compression & aggressive static asset caching
        $middleware->web(append: [
            \App\Http\Middleware\PerformanceHeadersMiddleware::class,
        ]);

        // Security headers
        $middleware->append(\App\Http\Middleware\SecurityHeadersMiddleware::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (\Illuminate\Database\QueryException $e, \Illuminate\Http\Request $request) {
            $msg = $e->getMessage();
            if (
                str_contains($msg, '2002')
                || str_contains($msg, '2006')
                || str_contains($msg, 'Connection refused')
                || str_contains($msg, 'No route to host')
                || str_contains($msg, 'server has gone away')
            ) {
                if ($request->expectsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Database server was momentarily busy. Please try again.',
                    ], 503);
                }

                if ($request->isMethod('POST') || $request->isMethod('PUT') || $request->isMethod('PATCH')) {
                    return redirect()->back()
                        ->withInput($request->except(['password', 'password_confirmation']))
                        ->with('error', 'Database connection was momentarily busy on the server. Your form data was preserved — please click Save again.');
                }

                return response(
                    '<!DOCTYPE html><html><head><meta charset="utf-8"><meta http-equiv="refresh" content="3"><title>Reconnecting…</title>'
                    . '<style>body{font-family:system-ui,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;background:#0f172a;color:#e2e8f0;text-align:center}'
                    . '.box{max-width:420px;padding:2rem;background:#1e293b;border-radius:12px;box-shadow:0 10px 30px rgba(0,0,0,.35)}'
                    . 'a{display:inline-block;margin-top:1rem;padding:.6rem 1.2rem;background:#10b981;color:#fff;text-decoration:none;border-radius:8px;font-weight:600}</style></head>'
                    . '<body><div class="box"><h2>Database Temporarily Unreachable</h2><p>The hosting database server is momentarily busy. Retrying automatically in 3 seconds…</p>'
                    . '<a href="javascript:location.reload()">Retry Now</a></div></body></html>',
                    503,
                    ['Content-Type' => 'text/html; charset=UTF-8', 'Retry-After' => '3']
                );
            }

            return null;
        });
    })->create();
