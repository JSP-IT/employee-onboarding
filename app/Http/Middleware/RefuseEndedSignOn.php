<?php

namespace App\Http\Middleware;

use App\Oidc\SignOnSessions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Signs out a person whose session the single sign-on provider has ended. The request goes on as with an expired session. */
class RefuseEndedSignOn
{
    public function handle(Request $request, Closure $next): Response
    {
        if (SignOnSessions::ended($request->session())) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return $next($request);
    }
}
