<?php

namespace App\OpenApi;

/**
 * Answer types that Scramble cannot infer from the code (they come out of the cache, a paginator
 * or App\Support\Cart), written as PHPDoc types for its #[Response] attribute.
 * tests/Feature/ApiDocsTest.php compares them with real answers, field by field.
 */
final class Shapes
{
    private const META = 'array{page: int, last_page: int, total: int}';

    public const PRODUCT = 'array{data: \App\Http\Resources\ProductResource}';

    public const PRODUCT_PAGE = 'array{data: list<\App\Http\Resources\ProductResource>, meta: '.self::META.'}';

    public const ORDER_PAGE = 'array{data: list<\App\Http\Resources\OrderResource>, meta: '.self::META.'}';

    public const CART = 'array{data: array{items: list<array{product_id: int, name: string, image_url: string|null, '
        .'unit_price_cents: int, quantity: int, line_total_cents: int, stock: int, available: bool}>, '
        .'total_cents: int, item_count: int}}';

    public const UPLOAD_FORM = 'array{key: string, url: string, fields: array<string, string>, max_bytes: int, expires_in: int}';
}
