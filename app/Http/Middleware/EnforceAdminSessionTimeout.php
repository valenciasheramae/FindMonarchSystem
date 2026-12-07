<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces idle timeout on authenticated administrative sessions.
 */
class EnforceAdminSessionTimeout
{
    public const SESSION_KEY = '_admin_last_activity_at';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user() || ! $request->hasSession()) {
            return $next($request);
        }

        $timeoutSeconds = max(1, (int) config('findmonarchs.admin_idle_timeout_minutes', 30)) * 60;
        $lastActivity = $request->session()->get(self::SESSION_KEY);
        $now = now()->timestamp;

        if (is_int($lastActivity) && ($now - $lastActivity) > $timeoutSeconds) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Session expired due to inactivity.'], 401);
            }

            return redirect()->route('login', ['timeout' => 1]);
        }

        $request->session()->put(self::SESSION_KEY, $now);

        return $next($request);
    }
}
