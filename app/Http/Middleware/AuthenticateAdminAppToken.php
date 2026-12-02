<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Admin;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * DISC-109: lets the native CMS app read CMS pages with its app token
 * (Authorization: Bearer …) instead of the browser's login cookie, and get
 * each page's data the way the CMS's own screens do (an Inertia JSON page),
 * so the app shows exactly what the CMS shows, from the CMS's own code. All
 * of the CMS's usual checks still run afterwards (`admin`, `admin.can:…`,
 * `admin.mother`), against the admin the token belongs to.
 *
 * Only requests that carry a bearer token are touched; a browser never
 * sends one to /admin, so the website itself is unaffected. A wrong token is
 * refused outright rather than falling back to a cookie.
 *
 * DISC-109 scope (owner approval 2026-12-02): viewing only, and only the
 * Dashboard and Orders pages. Anything else answers 403 until a later
 * finding is approved for it.
 */
class AuthenticateAdminAppToken
{
    /** Pages the app may read during DISC-109 (request paths, `$request->is()` patterns). */
    public const array ALLOWED_PATHS = [
        'admin/dashboard',
        'admin/dashboard/*',
        'admin/orders',
        'admin/orders/*',
    ];

    /** How often a token's "last used" time is written, so every page view isn't a database write. */
    private const int LAST_USED_WRITE_INTERVAL_SECONDS = 60;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $plainToken = $request->bearerToken();

        if ($plainToken === null || ! $request->is('admin', 'admin/*')) {
            return $next($request);
        }

        $token = PersonalAccessToken::findToken($plainToken);
        $admin = $token?->tokenable;

        if (! $token instanceof PersonalAccessToken || ! $admin instanceof Admin) {
            return response()->json(['message' => 'Your app login has ended. Please log in again.'], 401);
        }

        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return response()->json(['message' => 'This action is not available in the app yet.'], 403);
        }

        if (! $request->is(...self::ALLOWED_PATHS)) {
            return response()->json(['message' => 'This section is not available in the app yet.'], 403);
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subSeconds(self::LAST_USED_WRITE_INTERVAL_SECONDS))) {
            $token->forceFill(['last_used_at' => now()])->save();
        }

        // For this request only: never a browser session, never a cookie.
        Auth::guard('admin')->setUser($admin->withAccessToken($token));
        config(['session.driver' => 'array']);

        // Ask for the page's data as the CMS's own screens do (Inertia's JSON
        // page), always at the current asset version so it's never refused
        // as out of date.
        $request->headers->set('X-Inertia', 'true');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $request->headers->set('X-Inertia-Version', (string) app(HandleInertiaRequests::class)->version($request));

        return $next($request);
    }
}
