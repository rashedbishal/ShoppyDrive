<?php

use App\Http\Controllers\Api\AdminApp\AuthController as AdminAppAuthController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\LiveViewerController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SmsTestController;
use App\Http\Controllers\SteadfastWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/search/suggestions', [SearchController::class, 'suggestions'])->middleware('throttle:search-suggestions');

// DISC-161: an open product page checks in every 30 seconds for the live viewer count.
Route::post('/products/{product:id}/viewers', [LiveViewerController::class, 'checkIn'])->middleware('throttle:live-viewers')->name('products.viewers');

// Steadfast courier webhook — delivery status and other parcel/account events
Route::post('/steadfast/webhook', [SteadfastWebhookController::class, 'handle'])->middleware('throttle:webhook')->name('steadfast.webhook');

// SEC-013: reports from the report-only Content Security Policy.
Route::post('/csp-report', CspReportController::class)->middleware('throttle:client-errors');

// SMS forwarder phone — authenticated by its bearer token (see SmsTestController)
Route::post('/sms/receive', [SmsTestController::class, 'receive'])->middleware('throttle:sms-forwarder');

// OPS-005: liveness-only heartbeat from the same phone, pinged every 1-2
// minutes regardless of SMS traffic (see SmsForwarderHeartbeat).
Route::post('/sms/heartbeat', [SmsTestController::class, 'heartbeat'])->middleware('throttle:sms-forwarder-heartbeat');

// DISC-109: the native CMS app's login. Its token then opens the normal CMS
// pages (AuthenticateAdminAppToken). Same rate limit as the website's admin login.
Route::prefix('admin/v1')->name('api.admin.v1.')->group(function (): void {
    Route::post('/login', [AdminAppAuthController::class, 'login'])->middleware('throttle:admin-login')->name('login');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/logout', [AdminAppAuthController::class, 'logout'])->name('logout');
        Route::get('/me', [AdminAppAuthController::class, 'me'])->name('me');
    });
});
