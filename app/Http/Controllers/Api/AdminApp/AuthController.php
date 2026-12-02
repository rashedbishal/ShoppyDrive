<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AdminApp;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Support\AdminSections;
use App\Support\BrandColor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * DISC-109: login, logout and "who am I" for the native CMS app. The app
 * then sends its token to the normal CMS pages (AuthenticateAdminAppToken),
 * so every screen's data comes from the CMS's own code.
 *
 * Login is the website's admin login in token form: the same password check,
 * the same `admin-login` rate limit (on the route), the same failed-attempt
 * log line and the same Audit Trail entry.
 */
class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            // Shown on Admin › Admins so a phone can be recognised and signed out.
            'device_name' => ['required', 'string', 'max:100'],
        ]);

        $guard = Auth::guard('admin');

        if (! $guard->validate(['email' => $credentials['email'], 'password' => $credentials['password']])) {
            Log::warning('[Admin Auth] Failed login attempt', [
                'email' => $credentials['email'],
                'ip' => $request->ip(),
                'via' => 'app',
            ]);

            throw ValidationException::withMessages(['email' => 'Invalid admin credentials.']);
        }

        /** @var Admin $admin */
        $admin = $guard->getLastAttempted();

        $token = $admin->createToken($credentials['device_name']);

        activity('admin')
            ->causedBy($admin)
            ->event('login')
            ->log("Admin {$admin->name} ({$admin->email}) logged in to the CMS app on {$credentials['device_name']}.");

        return response()->json([
            'token' => $token->plainTextToken,
            'admin' => $this->adminSummary($admin),
        ]);
    }

    public function logout(Request $request): Response
    {
        $admin = $this->appAdmin($request);

        activity('admin')
            ->causedBy($admin)
            ->event('logout')
            ->log("Admin {$admin->name} ({$admin->email}) logged out of the CMS app.");

        $admin->currentAccessToken()->delete();

        return response()->noContent();
    }

    /**
     * What the app needs to draw its menu like the CMS sidebar: who is
     * signed in, which sections and abilities they hold (the mother admin
     * holds all), and the shop's brand colour.
     */
    public function me(Request $request): JsonResponse
    {
        $admin = $this->appAdmin($request);

        $sections = [];
        foreach (AdminSections::SECTIONS as $key => $section) {
            $sections[$key] = [
                'label' => $section['label'],
                'group' => $section['group'],
                'abilities' => array_values(array_filter(
                    AdminSections::abilitiesFor($key),
                    fn (string $ability): bool => $admin->canAccess($key, $ability),
                )),
            ];
        }

        return response()->json([
            'admin' => $this->adminSummary($admin),
            'sections' => $sections,
            'brand_color' => BrandColor::hex(),
        ]);
    }

    /** Only an admin's token may use the app; a token for anything else is refused. */
    private function appAdmin(Request $request): Admin
    {
        $user = $request->user();

        abort_unless($user instanceof Admin, 403, 'This login is not an admin login.');

        return $user;
    }

    /**
     * @return array{id: int, name: string, email: string, is_mother: bool}
     */
    private function adminSummary(Admin $admin): array
    {
        return [
            'id' => $admin->id,
            'name' => $admin->name,
            'email' => $admin->email,
            'is_mother' => (bool) $admin->is_mother,
        ];
    }
}
