<?php

namespace App\Http\Middleware;

use App\Support\PlatformSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApplyPlatformSettings
{
    public function handle(Request $request, Closure $next): Response
    {
        $settings = PlatformSettings::all();

        // Make the settings available to the next middleware.
        $request->attributes->set('platform_settings', $settings);

        return $next($request);
    }
}