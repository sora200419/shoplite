<?php

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
| Every Pest test in tests/Feature runs on Laravel's TestCase, inside a transaction that is
| rolled back afterwards. Tests run on MySQL (database shoplite_test), set in phpunit.xml.
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/**
 * Logs in as $user for the following requests. The sanctum guard keeps the user it resolved on an
 * earlier request in the same test, so the guards are reset first (CLAUDE.md, F-009); and that
 * request's auth:sanctum middleware made `sanctum` the default guard, so the session guard `web`
 * (the one Sanctum reads for SPA requests) is named explicitly.
 */
function signIn(User $user): User
{
    app('auth')->forgetGuards();
    test()->actingAs($user, 'web');

    return $user;
}

/** PUT /api/cart/items/{id} as the signed-in user. */
function setCart(Product $product, int $quantity): TestResponse
{
    return test()->putJson("/api/cart/items/{$product->id}", ['quantity' => $quantity]);
}

/**
 * POST /api/orders as the signed-in user, with a new Idempotency-Key unless one is given.
 *
 * @param  array<string, mixed>  $body
 */
function placeOrder(?string $key = null, array $body = []): TestResponse
{
    return test()->postJson('/api/orders', $body, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
}

/** An order written straight to the database (for lists and expiry, without the rate limit). */
function makeOrder(User $user, OrderStatus $status = OrderStatus::Pending, ?Carbon $expiresAt = null): Order
{
    $order = new Order;
    $order->user_id = $user->id;
    $order->idempotency_key = (string) Str::uuid();
    $order->status = $status;
    $order->total_cents = 0;
    $order->expires_at = $expiresAt ?? now()->addMinutes(15);
    $order->save();

    return $order;
}

/** A test-only password for test accounts. */
const TEST_PASSWORD = 'correct-horse-9';

/**
 * A valid registration body.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function validRegistration(array $overrides = []): array
{
    return array_merge([
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.test',
        'password' => TEST_PASSWORD,
        'password_confirmation' => TEST_PASSWORD,
    ], $overrides);
}
