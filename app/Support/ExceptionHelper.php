<?php

namespace App\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ExceptionHelper
{
    public static function sanitizeMessage(string $message): string
    {
        if ($message === '') {
            return '';
        }

        if (! mb_check_encoding($message, 'UTF-8')) {
            $detected = mb_detect_encoding($message, ['UTF-8', 'ISO-8859-1', 'Windows-1252', 'ASCII'], true) ?: 'ISO-8859-1';
            $message = mb_convert_encoding($message, 'UTF-8', $detected);
        }

        $message = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $message) ?? '';

        return trim($message);
    }

    public static function resolveStatusCode(\Throwable $e): int
    {
        if ($e instanceof ValidationException) return 422;
        if ($e instanceof AuthenticationException) return 401;
        if ($e instanceof AuthorizationException) return 403;
        if ($e instanceof ModelNotFoundException) return 404;
        if ($e instanceof NotFoundHttpException) return 404;
        if ($e instanceof MethodNotAllowedHttpException) return 405;
        if ($e instanceof QueryException) return 500;
        if ($e instanceof HttpExceptionInterface) return $e->getStatusCode();

        return 500;
    }
}