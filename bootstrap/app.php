<?php

use App\Support\Platform;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware(['web', 'idempotency'])->prefix('api/v1')->group(base_path('routes/platform.php'));
            Route::middleware(['web', 'idempotency'])->prefix('api/v1')->group(base_path('routes/tenant.php'));
            Route::middleware(['api', 'idempotency'])->prefix('api/v1')->group(base_path('routes/merchant.php'));
            Route::middleware(['api', 'idempotency'])->prefix('api/v1')->group(base_path('routes/marketplace.php'));
            Route::middleware(['api', 'idempotency'])->prefix('api/v1/mobile')->group(base_path('routes/tenant-mobile.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(\App\Http\Middleware\CorrelationId::class);
        $middleware->alias([
            'platform' => \App\Http\Middleware\PlatformSession::class,
            'perm' => \App\Http\Middleware\RequirePermission::class,
            'owner' => \App\Http\Middleware\RequirePlatformOwner::class,
            'idempotency' => \App\Http\Middleware\Idempotency::class,
            'tenant' => \App\Http\Middleware\TenantSession::class,
            'tperm' => \App\Http\Middleware\RequireTenantPermission::class,
            'merchant' => \App\Http\Middleware\MerchantSession::class,
            'mperm' => \App\Http\Middleware\RequireMerchantPermission::class,
            'token' => \App\Http\Middleware\TokenSession::class,
            'feature' => \App\Http\Middleware\RequireFeature::class,
            'appgate' => \App\Http\Middleware\AppGate::class,
        ]);
        $middleware->trustProxies(at: '*');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // refus métier attendus (409/422/403…) : réponse structurée, pas d'entrée d'erreur dans le journal
        $exceptions->dontReport(\App\Support\DomainError::class);
        $exceptions->render(function (Throwable $e, $request) {
            if (! $request->is('api/*')) {
                return null;
            }
            return match (true) {
                $e instanceof ValidationException => Platform::error('validation_failed', 'Certains champs sont invalides.', 422, ['fields' => $e->errors()]),
                $e instanceof AuthenticationException => Platform::error('unauthenticated', 'Session requise.', 401),
                $e instanceof TokenMismatchException => Platform::error('csrf_mismatch', 'Session expirée, rechargez la page.', 419),
                $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => Platform::error('not_found', 'Ressource introuvable.', 404),
                $e instanceof ThrottleRequestsException => Platform::error('rate_limited', 'Trop de tentatives, réessayez plus tard.', 429),
                $e instanceof \App\Support\DomainError => Platform::error($e->errorCode, $e->getMessage(), $e->status),
                $e instanceof HttpExceptionInterface => Platform::error('http_'.$e->getStatusCode(), $e->getMessage() ?: 'Erreur.', $e->getStatusCode()),
                default => config('app.debug') ? null : Platform::error('server_error', 'Erreur interne. Réessayez.', 500),
            };
        });
    })->create();
