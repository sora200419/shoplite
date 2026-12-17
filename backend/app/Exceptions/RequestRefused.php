<?php

namespace App\Exceptions;

use App\Support\ApiError;
use App\Support\ErrorCode;
use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * A request the API refuses for a business reason (empty cart, not enough stock, ...). Thrown
 * inside a transaction, it rolls everything back; App\Support\ApiError renders it with the
 * status that ApiError::statusFor() gives its code.
 *
 * Not reported (ShouldntReport): a sell-out or a refused order is an answer, not an error, and
 * logging each one with a stack trace would bury real errors such as a failed expiry scan.
 */
final class RequestRefused extends RuntimeException implements ShouldntReport
{
    /**
     * @param  array<string, array<int, string>>|null  $fields
     */
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message,
        public readonly ?array $fields = null,
    ) {
        parent::__construct($message);
    }

    public function status(): int
    {
        return ApiError::statusFor($this->errorCode);
    }
}
