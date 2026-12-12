<?php

namespace App\Http\Middleware;

use App\Support\PlatformSettings;
use Closure;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

class HandleInertiaRequests extends Middleware
{
    /**
     * Root Blade template.
     */
    protected $rootView = 'app';

    /**
     * Asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Keep platform settings available without changing the backend timezone.
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Reuse settings already loaded by ApplyPlatformSettings.
        // Only load them here if the earlier middleware did not run.
        $settings = $request->attributes->get('platform_settings');

        if (! is_array($settings)) {
            $settings = PlatformSettings::all();

            $request->attributes->set('platform_settings', $settings);
        }

        return parent::handle($request, $next);
    }

    /**
     * Shared data available on every Inertia page.
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        $settings = $request->attributes->get(
            'platform_settings',
            []
        );

        $platformName = $settings['platform_name'] ?? 'NACPASI';

        return [
            ...parent::share($request),

            /*
            |--------------------------------------------------------------------------
            | Application Information
            |--------------------------------------------------------------------------
            */
            'app' => [
                'name' => $platformName,
                'url' => config('app.url'),
            ],

            /*
            |--------------------------------------------------------------------------
            | Platform Settings
            |--------------------------------------------------------------------------
            */
            'platformSettings' => [
                'platform_name' => $platformName,

                'platform_tagline' => $settings['platform_tagline']
                    ?? 'Connect. Manage. Grow.',

                'support_email' => $settings['support_email'] ?? '',

                'support_phone' => $settings['support_phone'] ?? '',

                'company_name' => $settings['company_name'] ?? '',

                'company_address' => $settings['company_address'] ?? '',

                'company_website' => $settings['company_website'] ?? '',

                'country' => $settings['country'] ?? 'Tanzania',

                'currency' => $settings['currency'] ?? 'TZS',

                'timezone' => $settings['timezone']
                    ?? 'Africa/Dar_es_Salaam',

                'date_format' => $settings['date_format'] ?? 'd/m/Y',
            ],

            /*
            |--------------------------------------------------------------------------
            | Authentication
            |--------------------------------------------------------------------------
            */
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,

                    'name' => $user->name,

                    'email' => $user->email,

                    'roles' => $user->getRoleNames()->values(),

                    'permissions' => $user->getAllPermissions()
                        ->pluck('name')
                        ->values(),
                ] : null,
            ],

            /*
            |--------------------------------------------------------------------------
            | Flash Messages
            |--------------------------------------------------------------------------
            */
            'flash' => [
                'success' => fn () => $request->session()->get('success'),

                'error' => fn () => $request->session()->get('error'),

                'warning' => fn () => $request->session()->get('warning'),

                'info' => fn () => $request->session()->get('info'),

                'connection_test' => fn () => $request->session()->get('connection_test'),

                'mikrotik_router_token' => fn () => $request->session()->get('mikrotik_router_token'),
            ],
        ];
    }
}
