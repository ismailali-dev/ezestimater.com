<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Keeps the "New Users Viewer" admin role on the Contractors list.
 *
 * Voyager only needs `browse_admin` to open the dashboard (revenue, subscriptions, ...), and the app has a
 * few web routes that only check "logged in", so permissions alone are not enough. This allow-lists the
 * routes that role may use (ALLOWED_ROUTES). Everyone else passes straight through.
 */
class RestrictNewUsersViewer
{
    /**
     * The only routes the "New Users Viewer" role may open. Anything else redirects to the Contractors list
     * (GET) or is refused with 403. Kept in code, not config, so a stale cached config can never open it up.
     */
    public const ALLOWED_ROUTES = [
        'voyager.login',
        'voyager.postlogin',
        'voyager.logout',
        'voyager.voyager_assets', // Voyager's own CSS/JS/fonts
        'voyager.users.index',    // the Contractors list
        'logout',
    ];

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (!$user || !method_exists($user, 'isNewUsersViewer') || !$user->isNewUsersViewer()) {
            return $next($request);
        }

        $route = $request->route();
        $name = $route ? $route->getName() : null;

        if ($name && in_array($name, self::ALLOWED_ROUTES, true)) {
            return $next($request);
        }

        // A page the person clicked (e.g. the Dashboard link in the sidebar): send them to their list.
        if ($request->isMethod('GET') && !$request->expectsJson() && !$request->ajax()) {
            return redirect()->route('voyager.users.index');
        }

        abort(403, 'This account can only view new users.');
    }
}
