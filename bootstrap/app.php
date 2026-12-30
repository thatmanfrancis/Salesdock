<?php

use App\Http\Middleware\EnsureAwayCheckIn;
use App\Http\Middleware\EnsureReviewer;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\ShareWorkspace;
use App\Http\Middleware\WorkInOpenShop;
use App\Models\User;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'reviewer' => EnsureReviewer::class,
            'open-shop' => WorkInOpenShop::class,
            'workspace' => ShareWorkspace::class,
            'super' => EnsureSuperAdmin::class,
            'away' => EnsureAwayCheckIn::class,
        ]);
        $middleware->validateCsrfTokens(except: [
            'billing/webhook',
            'billing/webhook/paystack',
            'delivery/webhook/fez',
            'delivery/webhook/fez/*',
        ]);
        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo(function () {
            $user = Auth::user();

            return $user instanceof User ? $user->homePath() : '/dashboard';
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['fezUserId', 'fezPassword', 'fezSecretKey', 'cardNumber', 'expiry', 'cvv', 'pin', 'otp', 'flutterwave_secret_key', 'flutterwave_secret_hash', 'flutterwave_encryption_key', 'paystack_secret_key', 'meta_access_token', 'cpaas_api_key']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
