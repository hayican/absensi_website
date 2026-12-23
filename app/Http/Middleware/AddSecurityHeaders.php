<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class AddSecurityHeaders
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        if (! $headers->has('X-Frame-Options')) {
            $headers->set('X-Frame-Options', 'DENY');
        }

        if (! $headers->has('X-Content-Type-Options')) {
            $headers->set('X-Content-Type-Options', 'nosniff');
        }

        if (! $headers->has('Referrer-Policy')) {
            $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }

        if (! $headers->has('Permissions-Policy')) {
            $headers->set('Permissions-Policy', 'camera=(self), geolocation=(self), microphone=()');
        }

        if (($request->isSecure() || app()->isProduction()) && ! $headers->has('Strict-Transport-Security')) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        if (! $headers->has('Content-Security-Policy')) {
            $headers->set('Content-Security-Policy', $this->contentSecurityPolicy());
        }

        return $response;
    }

    private function contentSecurityPolicy(): string
    {
        // app.blade.php ships an inline appearance script, so script-src needs
        // 'unsafe-inline'; fonts load from Google Fonts (and Bunny via @fonts).
        $scriptSrc = "'self' 'unsafe-inline'";
        $styleSrc = "'self' 'unsafe-inline' https://fonts.bunny.net https://fonts.googleapis.com";
        $fontSrc = "'self' data: https://fonts.bunny.net https://fonts.gstatic.com";
        $connectSrc = "'self' https://*.tile.openstreetmap.org";

        if (app()->environment('local')) {
            // Vite dev server (HMR modules + websocket) in local development only.
            // Its public/hot origin can be a LAN/VPN IP, not only localhost.
            $origins = ['http://localhost:5173', 'http://127.0.0.1:5173'];
            if (Vite::isRunningHot()) {
                $origins[] = trim((string) file_get_contents(Vite::hotFile()));
            }
            $origins = array_unique($origins);
            $http = implode(' ', $origins);
            $ws = preg_replace('/\bhttp:/', 'ws:', $http);

            $scriptSrc .= ' '.$http;
            $styleSrc .= ' '.$http;
            $fontSrc .= ' '.$http;
            $connectSrc .= ' '.$http.' '.$ws;
        }

        return implode('; ', [
            "default-src 'self'",
            'script-src '.$scriptSrc,
            'style-src '.$styleSrc,
            "img-src 'self' data: blob: https://*.tile.openstreetmap.org",
            'font-src '.$fontSrc,
            'connect-src '.$connectSrc,
            "frame-ancestors 'none'",
            "base-uri 'self'",
            "form-action 'self'",
        ]);
    }
}
