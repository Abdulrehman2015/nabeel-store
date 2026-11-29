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

        // Security headers
        $middleware->append(\App\Http\Middleware\SecurityHeadersMiddleware::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (\Illuminate\Database\QueryException $e, \Illuminate\Http\Request $request) {
            $msg = $e->getMessage();
            if (str_contains($msg, '2002') || str_contains($msg, 'Connection refused')) {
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
            }

            return null;
        });
    })->create();
