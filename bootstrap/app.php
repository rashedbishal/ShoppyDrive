<?php

use App\Http\Middleware\AuthenticateAdminAppToken;
use App\Http\Middleware\AuthenticateAdminSession;
use App\Http\Middleware\BlockBlockedIp;
use App\Http\Middleware\CaptureTrafficSource;
use App\Http\Middleware\CheckCronHealth;
use App\Http\Middleware\ConditionallyEncryptHistory;
use App\Http\Middleware\EnsureAccountNotAnonymized;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureAdminPermission;
use App\Http\Middleware\EnsureCheckoutAccess;
use App\Http\Middleware\EnsureMotherAdmin;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\HidePrivatePagesFromSearchEngines;
use App\Http\Middleware\PreventRequestForgeryUnlessAppToken;
use App\Http\Middleware\RedirectAdminToDashboard;
use App\Http\Middleware\RedirectCustomerFromAdmin;
use App\Http\Middleware\RedirectToCanonicalDomain;
use App\Http\Middleware\RedirectToHttps;
use App\Http\Middleware\RefuseInsecureApi;
use App\Http\Middleware\RejectUntrustedHost;
use App\Http\Middleware\RememberAdminListUrl;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\StampPasswordResetRequestedAt;
use App\Http\Middleware\ThrottleFortifyActions;
use App\Http\Middleware\TrackDailyVisit;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin' => EnsureAdmin::class,
            'admin.session' => AuthenticateAdminSession::class,
            'admin.can' => EnsureAdminPermission::class,
            'admin.mother' => EnsureMotherAdmin::class,
            'admin.remember-list' => RememberAdminListUrl::class,
            'redirect-customer-from-admin' => RedirectCustomerFromAdmin::class,
            // SEC-021: a separate alias, not a same-named override of
            // inertia-laravel's own 'inertia.encrypt' — that package
            // registers its alias from its own service provider's boot(),
            // which runs after this configuration and would win the
            // conflict, silently reverting to unconditional encryption.
            // See ConditionallyEncryptHistory's own docblock for why this
            // needs to be conditional at all.
            'history.encrypt' => ConditionallyEncryptHistory::class,
            'checkout.access' => EnsureCheckoutAccess::class,
            'fortify.throttle' => ThrottleFortifyActions::class,
            'fortify.stamp-password-reset' => StampPasswordResetRequestedAt::class,
            'account.active' => EnsureAccountNotAnonymized::class,
        ]);
        // Admin access is decided BEFORE Laravel looks a record up from the
        // URL (route-model binding, SubstituteBindings). Without this, a
        // visitor or an under-privileged admin got a 404 for an order,
        // customer or product ID that does not exist and a redirect/403 for
        // one that does, which let anyone count the shop's records by trying
        // IDs. Each call inserts directly before SubstituteBindings, so the
        // order below is the order they run in.
        foreach ([
            RedirectCustomerFromAdmin::class,
            EnsureAdmin::class,
            AuthenticateAdminSession::class,
            EnsureAdminPermission::class,
            EnsureMotherAdmin::class,
        ] as $adminGate) {
            $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: $adminGate);
        }
        $middleware->prepend(SecurityHeaders::class);
        $middleware->api(prepend: [RefuseInsecureApi::class]);
        // _fbp/_fbc are written by the Meta Pixel in the browser, never by
        // Laravel, so they are never encrypted; without this they'd read as
        // null and the Conversions API could never send them.
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', '_fbp', '_fbc']);

        // SEC-011: only APP_URL's host (and its subdomains, so www still
        // reaches RedirectToCanonicalDomain) may be used. Every absolute
        // link the app builds from the request, including password-reset
        // emails, can then never point at a host an attacker supplied.
        // Laravel skips this in local and testing environments. The live
        // APP_URL host was confirmed as shoppydrive.com from the app's own
        // http→https 308 redirect target (RedirectToHttps reads APP_URL).
        // Kept as genuine defense in depth, but confirmed live this alone
        // does not reliably reject a forged Host — see RejectUntrustedHost
        // below, which is this finding's actual fix.
        $middleware->trustHosts();

        // INFRA-001: deploys put the site in maintenance mode while files sync
        // and migrations run. These server-to-server endpoints stay open so a
        // courier update or bKash/Nagad SMS sent during
        // that minute isn't turned away. `artisan down` records this list in
        // the maintenance file, so it is read by the code being replaced.
        $middleware->preventRequestsDuringMaintenance(except: [
            'api/steadfast/webhook',
            'api/sms/receive',
        ]);

        // Runs before session/cookie middleware so a www. visitor (and now a
        // plain-HTTP visitor — MED-18A) is redirected before anything gets
        // set for the wrong host/scheme, and so a blocked IP is declined
        // before a session/cart is ever started for it. RejectUntrustedHost
        // runs first of all of these (SEC-011): nothing else here should
        // ever act on a Host it didn't actually trust.
        $middleware->web(prepend: [
            RejectUntrustedHost::class,
            RedirectToCanonicalDomain::class,
            RedirectToHttps::class,
            BlockBlockedIp::class,
            // DISC-109: before the session starts, so a CMS app request
            // (bearer token) runs on a throwaway session and never a cookie.
            AuthenticateAdminAppToken::class,
        ]);

        // DISC-110: the CSRF check, skipped only for a request already
        // authenticated by the native CMS app's bearer token.
        $middleware->web(replace: [
            PreventRequestForgery::class => PreventRequestForgeryUnlessAppToken::class,
        ]);

        $middleware->web(append: [
            RedirectAdminToDashboard::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            // DISC-51: capped. Uncapped, the redesigned admin dashboard's
            // preload list (~100 files) made its response headers exceed
            // Hostinger CDN's limit, so every full load returned an instant
            // 504. The page's own <link rel="modulepreload"> tags still list
            // every file, so nothing stops being preloaded.
            AddLinkHeadersForPreloadedAssets::using(20),
            TrackDailyVisit::class,
            CheckCronHealth::class,
            CaptureTrafficSource::class,
            HidePrivatePagesFromSearchEngines::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
