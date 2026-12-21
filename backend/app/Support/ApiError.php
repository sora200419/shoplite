<?php

namespace App\Support;

use App\Exceptions\RequestRefused;
use App\Exceptions\StorageUnavailable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Builds the one API error envelope:
 * { "error": { "code": ErrorCode, "message": "...", "fields"?: { "field": ["..."] } } }.
 */
final class ApiError
{
    /**
     * @param  array<string, array<int, string>>|null  $fields
     * @param  array<string, mixed>  $headers
     */
    public static function response(
        ErrorCode $code,
        string $message,
        int $status,
        ?array $fields = null,
        array $headers = [],
    ): JsonResponse {
        $error = ['code' => $code->value, 'message' => $message];
        if ($fields !== null) {
            $error['fields'] = $fields;
        }

        return new JsonResponse(['error' => $error], $status, $headers);
    }

    /** The HTTP status of a business refusal (App\Exceptions\RequestRefused). */
    public static function statusFor(ErrorCode $code): int
    {
        return match ($code) {
            ErrorCode::IdempotencyKeyRequired => 400,
            ErrorCode::InsufficientStock, ErrorCode::OrderNotPending => 409,
            ErrorCode::CartEmpty, ErrorCode::ValidationFailed, ErrorCode::IdempotencyKeyReused => 422,
            default => 400,
        };
    }

    /**
     * Renders any exception thrown while handling an /api request. Laravel has already turned
     * authorization failures into 403, CSRF failures into 419 and missing models into 404.
     * Returns null for exceptions that carry their own response.
     */
    public static function fromException(Throwable $e): ?JsonResponse
    {
        if ($e instanceof HttpResponseException) {
            return null;
        }

        if ($e instanceof ValidationException) {
            return self::response(ErrorCode::ValidationFailed, 'The given data was invalid.', $e->status, $e->errors());
        }

        if ($e instanceof RequestRefused) {
            return self::response($e->errorCode, $e->getMessage(), $e->status(), $e->fields);
        }

        if ($e instanceof StorageUnavailable) {
            return self::response(ErrorCode::StorageUnavailable, $e->getMessage(), 503);
        }

        if ($e instanceof AuthenticationException) {
            return self::response(ErrorCode::Unauthenticated, 'You are not logged in.', 401);
        }

        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            [$code, $message] = match ($status) {
                403 => [ErrorCode::Forbidden, 'You are not allowed to do this.'],
                404 => [ErrorCode::NotFound, 'Not found.'],
                405 => [ErrorCode::MethodNotAllowed, 'This method is not allowed here.'],
                419 => [ErrorCode::CsrfTokenMismatch, 'Your session expired. Reload the page and try again.'],
                429 => [ErrorCode::TooManyAttempts, 'Too many attempts. Try again later.'],
                default => $status >= 500
                    ? [ErrorCode::ServerError, 'Something went wrong on our side.']
                    : [ErrorCode::HttpError, Response::$statusTexts[$status] ?? 'Request failed.'],
            };

            // Keeps Retry-After and the other rate-limit headers.
            return self::response($code, $message, $status, null, $e->getHeaders());
        }

        // Unexpected: Laravel still logs it; the client never sees the details.
        return self::response(ErrorCode::ServerError, 'Something went wrong on our side.', 500);
    }
}
