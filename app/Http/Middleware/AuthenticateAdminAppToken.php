<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Admin;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ViewErrorBag;
use Inertia\Inertia;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * DISC-109/DISC-110: lets the native CMS app use CMS pages with its app token
 * (Authorization: Bearer …) instead of the browser's login cookie. Reading a
 * page returns that page's data the way the CMS's own screens get it (an
 * Inertia JSON page); an approved action runs the CMS's own controller and
 * returns its result as JSON (the message it would have flashed, where it
 * would have redirected, or its form errors). All of the CMS's usual checks
 * still run (`admin`, `admin.can:…`, `admin.mother`, password gates, rate
 * limits), against the admin the token belongs to.
 *
 * Only requests that carry a bearer token are touched; a browser never
 * sends one to /admin, so the website itself is unaffected. A wrong token is
 * refused outright rather than falling back to a cookie.
 *
 * Scope (owner approvals 2026-12-02/03): DISC-109 reading the Dashboard and
 * Orders pages; DISC-110 the order, dashboard-target and block-IP actions;
 * DISC-111 trashed and incomplete order actions — all listed in
 * ALLOWED_ACTIONS. Anything else answers 403 until a later finding
 * is approved for it.
 */
class AuthenticateAdminAppToken
{
    /** Request attribute holding the app's admin; PreventRequestForgeryUnlessAppToken reads it. */
    public const string ATTRIBUTE = 'admin_app_admin';

    /**
     * DISC-111: the app login (Sanctum token) behind this request, when the
     * request came from the native app; null for a browser request.
     */
    public static function tokenFor(Request $request): ?PersonalAccessToken
    {
        $admin = $request->attributes->get(self::ATTRIBUTE);
        $token = $admin instanceof Admin ? $admin->currentAccessToken() : null;

        return $token instanceof PersonalAccessToken ? $token : null;
    }

    /** Pages the app may read (request paths, `$request->is()` patterns). */
    public const array ALLOWED_PATHS = [
        'admin/dashboard',
        'admin/dashboard/*',
        'admin/orders',
        'admin/orders/*',
        // DISC-112: return requests.
        'admin/returns',
        // DISC-113: customers, reviews and contact messages.
        'admin/customers',
        'admin/customers/*',
        'admin/reviews',
        'admin/contact-messages',
        // DISC-114: coupons (list, add/edit forms, product search for targeting).
        'admin/coupons',
        'admin/coupons/*',
        // DISC-115: flash sales (list, add/edit forms, product search).
        'admin/flash-sales',
        'admin/flash-sales/*',
        // DISC-116: product bundles (list, add/edit forms, product search).
        'admin/product-bundles',
        'admin/product-bundles/*',
        // DISC-117: categories (list, add/edit forms).
        'admin/categories',
        'admin/categories/*',
        // DISC-118: sub-categories (list, add/edit forms).
        'admin/sub-categories',
        'admin/sub-categories/*',
        // DISC-119: brands (list, add/edit forms).
        'admin/brands',
        'admin/brands/*',
        // DISC-120: attributes and their values (one page).
        'admin/attributes',
        // DISC-121: search keywords (one page).
        'admin/popular-keywords',
        // DISC-122: blocked IPs (one page).
        'admin/blocked-ips',
        // DISC-123: SMS patterns (one page).
        'admin/sms-patterns',
        // DISC-124: received SMS (one page).
        'admin/received-sms',
        // DISC-155: adding and editing a product (the two forms, and the
        // live stock the edit form re-reads every few seconds).
        'admin/products/create',
        'admin/products/*/edit',
        'admin/products/*/stock-state',
        // DISC-154: Newsletter (the subscriber list and the compose page).
        'admin/newsletter',
        'admin/newsletter/compose',
        // DISC-153: Landing Pages (the list, the new-page form and each
        // page's builder).
        'admin/landing-pages',
        'admin/landing-pages/create',
        'admin/landing-pages/*/edit',
        // DISC-152: the About Page settings page (its save is the shared
        // admin.settings.update opened in DISC-126).
        'admin/settings/about-page',
        // DISC-151: Blog (the list and each post's edit form; a new post's
        // form needs no page data).
        'admin/blogs',
        'admin/blogs/*/edit',
        // DISC-150: Policy & Info Pages (the list and each page's edit form).
        'admin/pages',
        'admin/pages/*/edit',
        // DISC-149: the Products list (search, filters and pages). Adding and
        // editing a product (admin/products/create, admin/products/*/edit)
        // stay website-only until the app has a rich-text editor.
        'admin/products',
        // DISC-148: Failed Jobs (one page and its pages; failed_jobs view).
        'admin/failed-jobs',
        // DISC-147: System Monitor (one page; failed_jobs view permission).
        'admin/monitor',
        // DISC-146: Storage Clean-up (one page; mother only by route middleware).
        'admin/storage-cleanup',
        // DISC-145: System Health (one page; mother only by route middleware).
        'admin/system-health',
        // DISC-144: the Error Log (one page; mother only by route middleware).
        // Its file download (admin/error-log/download) stays website-only.
        'admin/error-log',
        // DISC-143: the Audit Trail (one page, its log filter and pages).
        'admin/audit-trail',
        // DISC-142: Admins (list, add and edit forms; AdminController keeps
        // other admins' accounts mother-only).
        'admin/admins',
        'admin/admins/create',
        'admin/admins/*/edit',
        // DISC-141: Promotional Banners (list, add and edit forms, product picker).
        'admin/promotional-banners',
        'admin/promotional-banners/create',
        'admin/promotional-banners/*/edit',
        'admin/promotional-banners/products/search',
        // DISC-140: Hero Slides (list, add and edit forms).
        'admin/hero-slides',
        'admin/hero-slides/create',
        'admin/hero-slides/*/edit',
        // DISC-139: Homepage sections (list, section editor, product and brand pickers).
        'admin/homepage',
        'admin/homepage/*/edit',
        'admin/homepage/products/search',
        'admin/homepage/brands/search',
        // DISC-138: Stock Management (one page).
        'admin/stock',
        // DISC-137: General Settings (one page; its save is the shared
        // admin.settings.update opened in DISC-126).
        'admin/settings',
        // DISC-125: display order settings (one page).
        'admin/settings/display-order',
        // DISC-126: the Contact Page settings page.
        'admin/settings/contact-page',
        // DISC-127: the Social Config settings page.
        'admin/settings/social',
        // DISC-128: Courier Config, plus its Load Stores and Check Balance lookups.
        'admin/settings/courier',
        'admin/settings/pathao/stores',
        'admin/settings/steadfast/balance',
        // DISC-129: the Referral & Loyalty Program settings page.
        'admin/settings/referral',
        // DISC-130: the AI Assistant settings page.
        'admin/settings/ai-assistant',
        // DISC-131: the Marketing & Tracking settings page.
        'admin/settings/marketing',
        // DISC-132: the SMS Forwarder settings page.
        'admin/settings/sms-forwarder',
        // DISC-133: the Pixel & CAPI Log.
        'admin/pixel-capi-log',
        // DISC-134: the Security page (rate limits, cron monitoring).
        'admin/settings/security',
        // DISC-135: Security › Permanently delete a customer (search, summary).
        'admin/settings/security/customer-erasure/*',
        // DISC-136: Brand Colour (mother only by route middleware).
        'admin/settings/brand-color',
    ];

    /**
     * DISC-110 to DISC-155: actions the app may perform (route names).
     */
    public const array ALLOWED_ACTIONS = [
        'admin.orders.store',
        'admin.orders.cancel',
        'admin.orders.markRefunded',
        'admin.orders.updateShippingAddress',
        'admin.orders.destroy',
        'admin.orders.pathao.send',
        'admin.orders.steadfast.send',
        'admin.orders.pathao.refresh',
        'admin.orders.steadfast.refresh',
        'admin.orders.courier.recordConsignment',
        'admin.orders.courier.confirmNotCreated',
        'admin.orders.courier.confirmReturnedConsignment',
        'admin.orders.deliveryVerifications.store',
        'admin.orders.confirmLostParcel',
        // DISC-111: trashed and incomplete orders.
        'admin.orders.restore',
        'admin.orders.permanentDelete.confirm',
        'admin.orders.forceDelete',
        'admin.orders.incomplete.destroy',
        'admin.orders.incomplete.destroyAll',
        'admin.orders.incomplete.placeOrder',
        // DISC-112: return requests.
        'admin.returns.approve',
        'admin.returns.reject',
        'admin.returns.markRefunded',
        // DISC-113: customers, reviews and contact messages.
        'admin.customers.destroy',
        'admin.customers.restore',
        'admin.reviews.approve',
        'admin.reviews.reject',
        'admin.reviews.destroy',
        'admin.contact-messages.destroy',
        'admin.contact-messages.clear',
        // DISC-114: coupons.
        'admin.coupons.store',
        'admin.coupons.update',
        'admin.coupons.destroy',
        'admin.coupons.destroyMany',
        'admin.coupons.updateStatusMany',
        // DISC-115: flash sales.
        'admin.flash-sales.store',
        'admin.flash-sales.update',
        'admin.flash-sales.destroy',
        'admin.flash-sales.destroyMany',
        'admin.flash-sales.updateStatusMany',
        // DISC-116: product bundles.
        'admin.product-bundles.store',
        'admin.product-bundles.update',
        'admin.product-bundles.destroy',
        'admin.product-bundles.destroyMany',
        'admin.product-bundles.updateStatusMany',
        // DISC-117: categories.
        'admin.categories.store',
        'admin.categories.update',
        'admin.categories.destroy',
        'admin.categories.destroyMany',
        'admin.categories.updateStatusMany',
        'admin.categories.reorder',
        // DISC-118: sub-categories.
        'admin.sub-categories.store',
        'admin.sub-categories.update',
        'admin.sub-categories.destroy',
        'admin.sub-categories.destroyMany',
        'admin.sub-categories.updateStatusMany',
        // DISC-119: brands.
        'admin.brands.store',
        'admin.brands.update',
        'admin.brands.destroy',
        'admin.brands.destroyMany',
        'admin.brands.updateStatusMany',
        // DISC-120: attributes and attribute values.
        'admin.attributes.store',
        'admin.attributes.update',
        'admin.attributes.destroy',
        'admin.attribute-values.store',
        'admin.attribute-values.update',
        'admin.attribute-values.destroy',
        'admin.attribute-values.reorder',
        // DISC-121: search keywords.
        'admin.popular-keywords.store',
        'admin.popular-keywords.update',
        'admin.popular-keywords.destroy',
        'admin.popular-keywords.destroyMany',
        'admin.popular-keywords.updateStatusMany',
        'admin.popular-keywords.reorder',
        // DISC-122: blocked IPs.
        'admin.blocked-ips.store',
        'admin.blocked-ips.destroy',
        // DISC-123: SMS patterns.
        'admin.sms-patterns.store',
        'admin.sms-patterns.update',
        'admin.sms-patterns.destroy',
        'admin.sms-patterns.destroyMany',
        'admin.sms-patterns.updateStatusMany',
        // DISC-124: received SMS (delete re-checks the admin's password).
        'admin.received-sms.destroy',
        // DISC-125: display order settings.
        'admin.settings.display-order.update',
        // DISC-126: the one save shared by the six settings pages;
        // SettingController checks each submitted field group's permission.
        'admin.settings.update',
        // DISC-130: the AI Assistant settings save (key, on/off, model).
        'admin.settings.ai-assistant.update',
        // DISC-131: Marketing & Tracking saves. Custom code stays mother-only
        // inside MarketingSettingsController::updateCustomCode().
        'admin.settings.marketing.custom-code.update',
        'admin.settings.marketing.facebook-conversions-api.update',
        // DISC-132: SMS Forwarder token regeneration, test push and (mother
        // only, by route middleware) the notification key pair.
        'admin.settings.sms-forwarder.regenerate',
        'admin.settings.sms-forwarder.push-test',
        'admin.settings.sms-forwarder.push-keys.generate',
        // DISC-133: clearing the Pixel & CAPI Log (pixel_capi_log delete).
        'admin.pixel-capi-log.destroy',
        // DISC-134: Security saves; both stay mother-only inside
        // SecuritySettingsController.
        'admin.settings.security.update',
        'admin.settings.security.heartbeat.update',
        // DISC-135: customer erasure's two password steps (mother only by
        // route middleware; the marker is kept per app login, see
        // CustomerErasureService).
        'admin.settings.security.customer-erasure.confirm',
        'admin.settings.security.customer-erasure.destroy',
        // DISC-136: Brand Colour save and reset (mother only by route middleware).
        'admin.settings.brand-color.update',
        'admin.settings.brand-color.destroy',
        // DISC-138: password-confirmed manual stock add/remove.
        'admin.stock.adjust',
        // DISC-139: homepage section save, eye toggle and reorder.
        'admin.homepage.update',
        'admin.homepage.toggle-visibility',
        'admin.homepage.reorder',
        // DISC-140: hero slide create, save and delete.
        'admin.hero-slides.store',
        'admin.hero-slides.update',
        'admin.hero-slides.destroy',
        // DISC-141: promotional banner create, save and delete.
        'admin.promotional-banners.store',
        'admin.promotional-banners.update',
        'admin.promotional-banners.destroy',
        // DISC-142: admin account create, save, delete and phone sign-out
        // (same mother/self rules inside AdminController).
        'admin.admins.store',
        'admin.admins.update',
        'admin.admins.destroy',
        'admin.admins.app-logins.destroy',
        // DISC-143: clearing the audit trail (mother only, her password
        // through MotherPasswordGate, inside AuditTrailController).
        'admin.audit-trail.destroy',
        // DISC-144: clearing an error log file (mother only by route middleware).
        'admin.error-log.clear',
        // DISC-145: running the health checks now (mother only by route middleware).
        'admin.system-health.run',
        // DISC-146: moving unused uploads aside, putting a batch back and
        // deleting a 30-day-old batch (mother only by route middleware).
        'admin.storage-cleanup.quarantine',
        'admin.storage-cleanup.restore',
        'admin.storage-cleanup.destroy',
        // DISC-147: deleting parked jobs (mother only, with her password).
        'admin.monitor.parked-jobs.destroy',
        // DISC-148: retrying one or every failed job (failed_jobs update) and
        // deleting a failed-job record (failed_jobs delete).
        'admin.failed-jobs.retry',
        'admin.failed-jobs.retryAll',
        'admin.failed-jobs.destroy',
        // DISC-149: deleting a product and the crying-baby switch for all
        // products (products delete / update permissions).
        'admin.products.destroy',
        'admin.products.cry-baby.update-all',
        // DISC-150: saving a policy/info page (pages update), and the shared
        // rich-text editor's image upload (create or update on any section
        // with the editor, checked inside ContentImageController).
        'admin.pages.update',
        'admin.content-images.store',
        // DISC-151: Blog — adding, saving and deleting a post, and the bulk
        // publish/unpublish and delete (blog create / update / delete).
        'admin.blogs.store',
        'admin.blogs.update',
        'admin.blogs.destroy',
        'admin.blogs.updateStatusMany',
        'admin.blogs.destroyMany',
        // DISC-155: saving a new or edited product (products create /
        // update; a stock change still needs the admin's password).
        'admin.products.store',
        'admin.products.update',
        // DISC-154: Newsletter — removing a subscriber (newsletter delete)
        // and queueing a send (newsletter create).
        'admin.newsletter.destroy',
        'admin.newsletter.send',
        // DISC-153: Landing Pages — adding, saving (the page builder) and
        // deleting a page, the bulk activate/deactivate and delete, and the
        // builder's hero-slide and testimonial-image uploads (landing_pages
        // create / update / delete).
        'admin.landing-pages.store',
        'admin.landing-pages.update',
        'admin.landing-pages.destroy',
        'admin.landing-pages.updateStatusMany',
        'admin.landing-pages.destroyMany',
        'admin.landing-pages.slides.store',
        'admin.landing-pages.testimonial-images.store',
        'admin.dashboard.target',
        'admin.blocked-ips.store',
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

        $reading = $request->isMethod('GET') || $request->isMethod('HEAD');

        if (! $reading && ! in_array($request->route()?->getName(), self::ALLOWED_ACTIONS, true)) {
            return response()->json(['message' => 'This action is not available in the app yet.'], 403);
        }

        if ($reading && ! $request->is(...self::ALLOWED_PATHS)) {
            return response()->json(['message' => 'This section is not available in the app yet.'], 403);
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subSeconds(self::LAST_USED_WRITE_INTERVAL_SECONDS))) {
            $token->forceFill(['last_used_at' => now()])->save();
        }

        // For this request only: never a browser session, never a cookie. The
        // in-memory session must be the one every part of the request uses —
        // StartSession (the manager's default driver), the redirector that
        // back()->with() flashes into, and the URL generator — or an action's
        // flashed message would land in a different session than the one
        // actionResult() reads. (Tests run on the array driver already, so
        // only a real request shows the difference.)
        Auth::guard('admin')->setUser($admin->withAccessToken($token));
        config(['session.driver' => 'array']);
        $store = app('session')->driver('array');
        app()->instance('session.store', $store);
        app('redirect')->setSession($store);
        app('url')->setSessionResolver(fn () => $store);
        $request->attributes->set(self::ATTRIBUTE, $admin);

        // Ask the way the CMS's own screens do (Inertia), always at the
        // current asset version so it's never refused as out of date; errors
        // come back as JSON rather than a redirect.
        $request->headers->set('X-Inertia', 'true');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $request->headers->set('X-Inertia-Version', (string) app(HandleInertiaRequests::class)->version($request));
        $request->headers->set('Accept', 'application/json');

        $response = $next($request);

        return $reading ? $response : $this->actionResult($request, $response);
    }

    /**
     * Turns an action's redirect into JSON: the messages it flashed (success,
     * error, info and the toast), where it redirected, and any errors it put
     * on the form — so the app shows exactly what the CMS would.
     */
    private function actionResult(Request $request, Response $response): Response
    {
        if (! $response instanceof RedirectResponse || ! $request->hasSession()) {
            return $response;
        }

        $session = $request->session();
        // back()->withErrors() leaves a ViewErrorBag, but saving the session
        // (StartSession, which has already run here) turns it into a plain
        // array of bags, each {format, messages}; read either shape.
        $errorBag = $session->get('errors');
        $messages = match (true) {
            $errorBag instanceof ViewErrorBag => $errorBag->getBag('default')->messages(),
            is_array($errorBag) => (array) ($errorBag['default']['messages'] ?? []),
            default => [],
        };
        $errors = collect($messages)->map(fn (mixed $list): string => (string) (is_array($list) ? ($list[0] ?? '') : $list))->all();

        $body = [
            'redirect' => $response->getTargetUrl(),
            'flash' => array_filter([
                'success' => $session->get('success'),
                'error' => $session->get('error'),
                'info' => $session->get('info'),
                'toast' => Inertia::getFlashed($request)['toast'] ?? null,
            ], fn (mixed $value): bool => $value !== null),
        ];

        if ($errors !== []) {
            return new JsonResponse([
                'message' => (string) (reset($errors) ?: 'Please check the form.'),
                'errors' => $errors,
                ...$body,
            ], 422);
        }

        return new JsonResponse($body);
    }
}
