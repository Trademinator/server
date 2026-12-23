<?php

namespace App\Http\Middleware;

use App\Domain\Commercial\Emergency;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountActive
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->suspended_at !== null || $request->user()?->commercial_closed_at !== null) {
            Auth::guard('web')->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
            abort(403, 'This account is suspended.');
        }

        if ($request->user() && ! $request->is('owner/*', 'logout', 'subscription', 'subscription/*', 'settings/*', 'user/*', 'confirm-password', 'login', 'register', 'email/*', 'password/*')) {
            $rules = Emergency::rules($request->user()->getKey());
            abort_if(Emergency::blocked($rules), 403, 'Access restricted by Server policy.');
        }

        return $next($request);
    }
}
