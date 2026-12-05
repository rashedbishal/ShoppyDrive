<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\LiveViewerCounter;
use App\Support\LiveViewerSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * DISC-161: an open product page checks in here every 30 seconds and gets
 * back how many browsers are on that page now (the "N people watching"
 * badge). Lives in the api routes, so no session is started or written.
 */
class LiveViewerController extends Controller
{
    public function checkIn(Request $request, Product $product, LiveViewerCounter $counter): JsonResponse
    {
        abort_unless(LiveViewerSettings::enabled() && $product->isPubliclyVisible(), 404);

        // Same rule as TrackDailyVisit: crawlers are never counted.
        if ($this->isBot($request)) {
            return response()->json(['count' => null], 403);
        }

        $validated = $request->validate([
            // The browser's own random id (crypto.randomUUID()); stored only as a hash.
            'visitor_id' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
        ]);

        return response()->json(['count' => $counter->checkIn($product, $validated['visitor_id'])]);
    }

    private function isBot(Request $request): bool
    {
        $userAgent = (string) $request->userAgent();

        return $userAgent === '' || preg_match('/bot|crawl|spider|slurp|facebookexternalhit|bingpreview/i', $userAgent) === 1;
    }
}
