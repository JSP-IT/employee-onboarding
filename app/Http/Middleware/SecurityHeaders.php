<?php

namespace App\Http\Middleware;

use App\Oidc\Settings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // No inline scripts or styles and no third-party resources. While the Vite development server runs, its
        // address is allowed as well.
        $dev = Vite::isRunningHot() ? ' '.rtrim((string) file_get_contents(public_path('hot'))) : '';
        $devSocket = $dev === '' ? '' : ' '.preg_replace('#^http#', 'ws', trim($dev));
        // Signing out redirects the sign-out form to the single sign-on provider.
        $formTargets = Settings::enabled() && Settings::issuerOrigin() !== '' ? ' '.Settings::issuerOrigin() : '';
        $response->headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'self'",
            "script-src 'self'{$dev}",
            "style-src 'self'{$dev}",
            "img-src 'self' data:",
            "font-src 'self'",
            "connect-src 'self'{$dev}{$devSocket}",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'{$formTargets}",
            "frame-ancestors 'none'",
        ]));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }
        if ($request->user() !== null) {
            // Pages with personal data are not stored by the browser or proxies.
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
