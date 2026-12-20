<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\SetTenantContext;
use App\Http\Middleware\ThrottleBySource;
use App\Http\Middleware\VerifyWebhookSignature;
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
    ->withCommands()
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(AssignRequestId::class);

        $middleware->alias([
            'webhook.verify' => VerifyWebhookSignature::class,
            'webhook.throttle' => ThrottleBySource::class,
            'api.tenant' => SetTenantContext::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'webhooks/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api', 'api/*', 'webhooks', 'webhooks/*')
                || $request->expectsJson(),
        );
    })->create();
