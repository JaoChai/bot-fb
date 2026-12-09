<?php

use App\Exceptions\CircuitOpenException;
use App\Http\Middleware\CacheHeaders;
use App\Http\Middleware\CompressResponse;
use App\Http\Middleware\EnsureRegistrationOpen;
use App\Http\Middleware\RedisFallbackMiddleware;
use App\Http\Middleware\SanitizeInput;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ValidateJsonContent;
use App\Http\Middleware\WebhookThrottle;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Sentry\Breadcrumb;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Global middleware applied to all requests
        // CacheHeaders FIRST in prepend = runs LAST on response (final word on cache headers)
        $middleware->prepend([
            RedisFallbackMiddleware::class,
            CacheHeaders::class,
            HandleCors::class,
            SecurityHeaders::class,
        ]);

        // TrustProxies: REPLACE Laravel's stock proxy middleware instead of
        // prepending ours alongside it. The stock one stays in the global
        // stack and runs after a prepended copy, resetting the trusted
        // proxies to none — X-Forwarded-Proto from the Cloudflare Worker was
        // ignored and generated URLs came out as http:// (QA 2026-12-09).
        $middleware->replace(TrustProxies::class, App\Http\Middleware\TrustProxies::class);

        // Don't redirect to login - return null to throw AuthenticationException
        // which will be caught by our custom exception handler and return 401 JSON
        // This is an API-only application, no web login page exists
        $middleware->redirectGuestsTo(fn () => null);

        // API middleware group additions
        $middleware->api(prepend: [
            ValidateJsonContent::class,
            SanitizeInput::class,
        ]);

        // Compression runs after response is generated
        $middleware->api(append: [
            CompressResponse::class,
        ]);

        // Exclude webhook routes from CSRF protection
        $middleware->validateCsrfTokens(except: [
            'webhook/*',
        ]);

        // Define middleware aliases for route-level usage
        $middleware->alias([
            'throttle.auth' => ThrottleRequests::class.':auth',
            'throttle.api' => ThrottleRequests::class.':api',
            'throttle.webhook' => WebhookThrottle::class.':webhook',
            'throttle.bot-test' => ThrottleRequests::class.':bot-test',
            'throttle.uploads' => ThrottleRequests::class.':uploads',
            'throttle.qa-inspector-read' => ThrottleRequests::class.':qa-inspector-read',
            'throttle.qa-inspector-write' => ThrottleRequests::class.':qa-inspector-write',
            'throttle.qa-report-generate' => ThrottleRequests::class.':qa-report-generate',
            'registration.open' => EnsureRegistrationOpen::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Sentry error monitoring integration
        Integration::handles($exceptions);

        // Add breadcrumb for CircuitOpenException to help debug cascading failures
        $exceptions->report(function (CircuitOpenException $e): void {
            if (app()->bound('sentry')) {
                \Sentry\addBreadcrumb(
                    new Breadcrumb(
                        level: Breadcrumb::LEVEL_WARNING,
                        type: 'default',
                        category: 'circuit_breaker',
                        message: "Circuit open for service: {$e->getService()}",
                        metadata: [
                            'service' => $e->getService(),
                            'exception_message' => $e->getMessage(),
                        ],
                        timestamp: time()
                    )
                );
            }
        });

        // Return JSON 401 for unauthenticated API requests instead of redirecting
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'Unauthenticated.',
                    'error' => 'Token expired or invalid. Please login again.',
                ], 401);
            }
        });

        // Return JSON 503 for CircuitOpenException (Service Unavailable)
        $exceptions->render(function (CircuitOpenException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'Service temporarily unavailable.',
                    'error' => 'The service is experiencing issues. Please try again later.',
                    'service' => $e->getService(),
                ], 503);
            }
        });
    })->create();
