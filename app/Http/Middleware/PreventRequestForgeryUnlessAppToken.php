<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Admin;
use Closure;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;

/**
 * DISC-110: Laravel's CSRF check, except for a request that
 * AuthenticateAdminAppToken has already authenticated by the native CMS
 * app's bearer token. CSRF protects a browser's cookie-based login from
 * being used by another site; the app sends no cookie and proves itself with
 * a token that a browser never sends on its own, so the check doesn't apply.
 * Every other request — every browser form — is checked exactly as before.
 */
class PreventRequestForgeryUnlessAppToken extends PreventRequestForgery
{
    /**
     * @param  Request  $request
     */
    public function handle($request, Closure $next)
    {
        if ($request->attributes->get(AuthenticateAdminAppToken::ATTRIBUTE) instanceof Admin) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
