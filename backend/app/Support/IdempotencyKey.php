<?php

namespace App\Support;

use App\Exceptions\RequestRefused;
use Illuminate\Http\Request;

/**
 * The Idempotency-Key header of a request that must not happen twice: placing an order
 * (App\Support\OrderPlacement) and paying one (App\Support\OrderPayment).
 */
final class IdempotencyKey
{
    /** 1 to 64 letters, digits, "-" or "_" (a UUID fits). \z, not $: `$` also accepts a trailing newline. */
    public const PATTERN = '/^[A-Za-z0-9_-]{1,64}\z/';

    /**
     * The request's key.
     *
     * @param  string  $action  what the key is new for, in the message: "order", "payment"
     *
     * @throws RequestRefused 400 IDEMPOTENCY_KEY_REQUIRED when it is missing or malformed
     */
    public static function from(Request $request, string $action): string
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || preg_match(self::PATTERN, $key) !== 1) {
            throw new RequestRefused(
                ErrorCode::IdempotencyKeyRequired,
                "Send an Idempotency-Key header (1 to 64 letters, digits, \"-\" or \"_\"), new for each {$action}.",
            );
        }

        return $key;
    }
}
