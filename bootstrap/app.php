<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'auth' => \App\Http\Middleware\Authenticate::class,
            'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
            'auth.session' => \Illuminate\Session\Middleware\AuthenticateSession::class,
            'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
            'can' => \Illuminate\Auth\Middleware\Authorize::class,
            'permission' => \App\Http\Middleware\PermissionMiddleware::class,
            'succursale' => \App\Http\Middleware\SuccursaleMiddleware::class,
            'caisse.access' => \App\Http\Middleware\CheckCaisseAccess::class,
            '2fa' => \App\Http\Middleware\TwoFactorMiddleware::class,
            'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
            'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
            'signed' => \Illuminate\Routing\Middleware\ValidateSignature::class,
            'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
            'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
            'abilities' => \Laravel\Sanctum\Http\Middleware\CheckAbilities::class,
            'ability' => \Laravel\Sanctum\Http\Middleware\CheckForAnyAbility::class,
            'shared.session' => \App\Http\Middleware\SharedSessionAuth::class,
            'api.key' => \App\Http\Middleware\ApiKeyMiddleware::class,
            'comptable.holding' => \App\Http\Middleware\ComptableHoldingMiddleware::class,
        ]);

        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
            \App\Http\Middleware\EnsureAccountActive::class,
        ]);
        $middleware->statefulApi();
        $middleware->api(append: [\App\Http\Middleware\EnsureAccountActive::class]);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        // HandleCors fait déjà partie de la pile globale de Laravel.
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->renderable(function (\Throwable $e, Request $request) {
            if (!($request->is('api/*') || $request->expectsJson() || $request->ajax())) {
                return null;
            }
            if ($e instanceof HttpResponseException) {
                return $e->getResponse();
            }

            $status = match (true) {
                $e instanceof AuthenticationException => 401,
                $e instanceof ValidationException => $e->status,
                $e instanceof ModelNotFoundException => 404,
                $e instanceof HttpExceptionInterface => $e->getStatusCode(),
                default => 500,
            };

            $message = match (true) {
                $status === 401 => 'Non authentifié',
                $e instanceof ValidationException => $e->getMessage(),
                config('app.debug') => mb_scrub($e->getMessage(), 'UTF-8'),
                $status === 403 => 'Accès non autorisé',
                $status === 404 => 'Ressource introuvable',
                $status === 429 => 'Trop de requêtes',
                $status >= 500 => 'Erreur interne du serveur',
                default => 'Requête refusée',
            };

            if ($status >= 500) {
                Log::error('Exception traitée', [
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'path' => $request->path(),
                    'ip' => $request->ip(),
                ]);
            }

            $data = ['success' => false, 'message' => $message, 'error' => class_basename($e)];

            if ($e instanceof ValidationException) {
                $data['errors'] = $e->errors();
            }
            if (config('app.debug')) {
                $data += ['file' => $e->getFile(), 'line' => $e->getLine()];
            }

            $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];

            return response()->json($data, $status, $headers, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        });

        $exceptions->reportable(function (\Throwable $e) {
            foreach (['Back-Forward Cache', 'WebSocket connection', 'Pusher'] as $bruit) {
                if (str_contains($e->getMessage(), $bruit)) {
                    return false;
                }
            }

            return true;
        });
    })
    ->create();
