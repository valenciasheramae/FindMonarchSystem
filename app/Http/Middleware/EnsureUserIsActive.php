<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ensures the authenticated user account remains active; logs out deactivated accounts immediately.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user()?->fresh();

        if (! $user || ! $user->is_active) {
            Auth::logout();
            Auth::forgetGuards();

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Account is inactive or unauthenticated.'], 403);
            }

            return redirect()->route('login')->withErrors([
                'email' => 'Your account is inactive. Contact an Administrator.',
            ]);
        }

        return $next($request);
    }
}
