<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeadersMiddleware
{
    /**
     * Add security headers to response and strip cookies from static assets.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $isHttps = $request->isSecure()
            || $request->header('X-Forwarded-Proto') === 'https'
            || $request->header('HTTP_X_FORWARDED_PROTO') === 'https'
            || $request->header('X-Forwarded-Ssl') === 'on'
            || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
            || app()->environment('production');

        $csp = implode(' ', [
            "default-src 'self';",
            "script-src 'self' 'unsafe-inline' 'unsafe-eval' https://cdn.jsdelivr.net https://unpkg.com https://www.googletagmanager.com https://connect.facebook.net;",
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://fonts.bunny.net https://cdn.jsdelivr.net https://unpkg.com;",
            "font-src 'self' https://fonts.gstatic.com https://fonts.bunny.net data:;",
            "img-src 'self' data: blob: https:;",
            "connect-src 'self' https://nominatim.openstreetmap.org https://*.tile.openstreetmap.org https://www.google-analytics.com https://www.googletagmanager.com;",
            "frame-src 'self' https://www.google.com;",
            "frame-ancestors 'self';",
            "object-src 'none';",
            "base-uri 'self';",
            "form-action 'self' http: https: https://wa.me;",
            $isHttps ? 'upgrade-insecure-requests;' : '',
        ]);
        $csp = trim(preg_replace('/\s+/', ' ', $csp));

        $response->headers->set('Content-Security-Policy', $csp);
        $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set(
            'Permissions-Policy',
            'camera=(), microphone=(), geolocation=(self), accelerometer=(), autoplay=(), browsing-topics=(), display-capture=(), encrypted-media=(), fullscreen=(self), gyroscope=(), magnetometer=(), midi=(), picture-in-picture=(self), usb=(), xr-spatial-tracking=()'
        );
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin-allow-popups');
        $response->headers->set('Cross-Origin-Embedder-Policy', 'unsafe-none');
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-site');

        $uri = $request->getRequestUri();
        if (
            str_contains($uri, 'favicon')
            || preg_match('/\.(css|js|jpe?g|png|gif|webp|svg|ico|woff|woff2|ttf|otf|eot|map)(\?.*)?$/i', $uri)
        ) {
            $response->headers->remove('Set-Cookie');
            $response->headers->remove('Cookie');
        }

        return $response;
    }
}
