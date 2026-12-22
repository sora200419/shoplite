<?php

namespace App\OpenApi;

use App\Support\ErrorCode;
use Attribute;

/**
 * Documents one error a controller method can answer with, for the API docs page only (it does
 * nothing at runtime). Errors that follow from the route are added by DescribeOperation: 401, 403,
 * 419 and 429 from its middleware, a missing record and failed validation from the method itself.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class Fails
{
    public function __construct(public int $status, public ErrorCode $code) {}
}
