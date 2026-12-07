<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts route access to users holding one of the required UserRole values.
 */
class EnsureUserHasRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user) {
            return redirect()->route('login');
        }

        $allowedRoles = array_values(array_filter(array_map(
            static fn (string $role): ?UserRole => UserRole::tryFrom($role),
            $roles,
        )));

        if ($allowedRoles === [] || ! $user->hasRole(...$allowedRoles)) {
            $routeName = $request->route()?->getName();
            $message = in_array($routeName, ['admin.api.map-versions.publish', 'admin.api.map-versions.rollback'], true)
                ? 'Only an Administrator can publish or roll back a map version. Map Editors can save and edit drafts only.'
                : 'You do not have permission to access this area.';

            abort(403, $message);
        }

        return $next($request);
    }
}
