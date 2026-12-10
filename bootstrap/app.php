<?php

use App\Exceptions\LoyaltyRuleException;
use App\Http\Middleware\AuthenticatePosApi;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind Cloudflare: take the visitor's IP and https from the
        // X-Forwarded-* headers, so /verify's throttle and Turnstile see the
        // customer, not a Cloudflare edge shared by everyone.
        $middleware->trustProxies(at: '*');

        $middleware->alias([
            'pos.api' => AuthenticatePosApi::class,
        ]);

        // Only the loyalty dashboard (/admin) signs in.
        $middleware->redirectGuestsTo(fn () => route('admin.login'));
        $middleware->redirectUsersTo(fn () => route('admin.outlets.index'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // PINs are never put back into the session with the old input.
        $exceptions->dontFlash(['pin', 'current_pin', 'new_pin', 'new_pin_confirmation']);

        // A loyalty rule refusal not caught on the way: { message, reason },
        // the same as the API's own refusals.
        $exceptions->render(fn (LoyaltyRuleException $e) => response()->json(
            ['message' => $e->getMessage(), 'reason' => $e->reason],
            $e->status,
        ));

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
