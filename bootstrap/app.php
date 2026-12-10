<?php

use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\AttachRequestContext;
use App\Http\Middleware\EnsureActiveStore;
use App\Http\Middleware\EnsureSessionIsCurrent;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Sentry\Laravel\Integration;
use Spatie\Csp\AddCspHeaders;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [EnsureSessionIsCurrent::class]);
        $middleware->append([AttachRequestContext::class, AddCspHeaders::class, AddSecurityHeaders::class]);
        $middleware->validateCsrfTokens(except: ['webhooks/shopify/*', 'webhooks/shipstation/*']);

        $trustedProxies = array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '')))));
        if ($trustedProxies !== []) {
            $middleware->trustProxies(at: $trustedProxies);
        }

        $middleware->alias([
            'active.store' => EnsureActiveStore::class,
        ]);

        $middleware->redirectGuestsTo(fn (Request $request): string => route('login'));
        $middleware->redirectUsersTo(fn (Request $request): string => route('dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['credentials', 'access_token', 'refresh_token', 'client_secret', 'shipstation_v2_api_key', 'db_password', 'shopify_access_token', 'shopify_client_secret', 'shopify_webhook_secret', 'shipstation_api_key', 'shipstation_api_secret', 'mail_password', 'slack_webhook_url', 'discord_webhook_url']);
        Integration::handles($exceptions);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
