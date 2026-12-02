<?php

use App\Http\Middleware\ValidateProviderSignature;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware([SubstituteBindings::class, ValidateProviderSignature::class])
                ->where(['provider' => 'twilio|telnyx'])
                ->group(base_path('routes/telephony.php'));
        },
    )
    // The inbox signs in with Sanctum's session cookie, so channel sign-in sits with the rest of its API.
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // No proxy trust: on this server PHP-FPM already receives the real client address and
        // HTTPS=on from nginx/Apache, while X-Forwarded-* headers arrive straight from the client.
        // Trusting them let anyone spoof their IP (rate limits) and the host used in emailed links.
        // If this app ever moves behind a real proxy/CDN, trust that proxy's addresses only.
        // Twilio signs webhook fields exactly as sent, so they must reach the signature check untouched:
        // trimming would make a text ending in a space fail it.
        $middleware->trimStrings(except: [fn (Request $request) => $request->is('twilio/*')]);
        $middleware->convertEmptyStringsToNull(except: [fn (Request $request) => $request->is('twilio/*')]);
        $middleware->redirectGuestsTo('/admin/login');
        $middleware->statefulApi();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
