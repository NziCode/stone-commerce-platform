<?php

declare(strict_types=1);

namespace App\Modules\Core\Http;

use App\Modules\Core\Domain\StoneCodeValidation;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class Problem
{
    public static function render(Throwable $error, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*')) {
            return null;
        }
        $status = match (true) {
            $error instanceof AuthenticationException => 401,
            $error instanceof AuthorizationException => 403,
            $error instanceof TokenMismatchException => 419,
            $error instanceof ValidationException => 422,
            $error instanceof UniqueConstraintViolationException => 409,
            $error instanceof HttpExceptionInterface => $error->getStatusCode(),
            default => 500,
        };
        [$code, $title] = match ($status) {
            401 => ['UNAUTHENTICATED', 'ورود معتبر لازم است.'],
            403 => ['FORBIDDEN', 'دسترسی مجاز نیست.'],
            404 => ['NOT_FOUND', 'رکورد یافت نشد.'],
            409 => ['CONFLICT', 'درخواست با وضعیت فعلی سازگار نیست.'],
            412 => ['STALE_VERSION', 'نسخه رکورد تغییر کرده است.'],
            419 => ['CSRF_MISMATCH', 'نشست را تازه‌سازی کنید.'],
            422 => ['VALIDATION_ERROR', 'ورودی نامعتبر است.'],
            428 => ['VERSION_REQUIRED', 'نسخه رکورد لازم است.'],
            429 => ['RATE_LIMITED', 'کمی بعد دوباره تلاش کنید.'],
            default => ['REQUEST_FAILED', 'درخواست انجام نشد.'],
        };
        $body = ['type' => '/problems/'.strtolower($code), 'title' => $title, 'status' => $status, 'code' => $code];
        if ($error instanceof ValidationException) {
            $body['errors'] = array_map(fn (string $field): array => [
                'field' => $field, 'code' => 'INVALID_FIELD',
                'message' => $error instanceof StoneCodeValidation ? $error->errors()[$field][0] : 'مقدار این فیلد معتبر نیست.',
            ], array_keys($error->errors()));
        }
        $headers = $error instanceof HttpExceptionInterface ? $error->getHeaders() : [];
        $headers['Content-Type'] = 'application/problem+json';
        $headers['Cache-Control'] = 'no-store';

        return response()->json($body, $status, $headers);
    }
}
