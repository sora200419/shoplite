<?php

use App\Enums\OrderStatus;
use App\Exceptions\RequestRefused;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

/*
| Placing an order: stock reserved in one transaction, prices from the database, one order per
| Idempotency-Key. Real concurrent requests are fired by scripts/smoke-orders.sh; here each rule
| is checked on its own, and the same-key race is recreated deterministically.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-03-02 10:00:00'));
});

it('places the cart as an order, priced from the database, ignoring price and user_id in the body', function () {
    $other = User::factory()->create();
    $user = signIn(User::factory()->create());
    $lamp = Product::factory()->create(['name' => 'Desk lamp', 'price_cents' => 2599, 'stock' => 5]);
    $pen = Product::factory()->create(['name' => 'Pen', 'price_cents' => 150, 'stock' => 10]);
    setCart($lamp, 2)->assertOk();
    setCart($pen, 3)->assertOk();

    $response = placeOrder('order-1', ['price_cents' => 1, 'total_cents' => 1, 'user_id' => $other->id])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.total_cents', 2 * 2599 + 3 * 150)
        ->assertJsonPath('data.expires_at', '2026-03-02T10:15:00Z')
        ->assertJsonPath('data.seconds_left', 900)
        ->assertJsonPath('data.items.0.product_name', 'Desk lamp')
        ->assertJsonPath('data.items.0.unit_price_cents', 2599)
        ->assertJsonPath('data.items.0.line_total_cents', 5198)
        ->assertJsonPath('data.items.1.quantity', 3);
    $response->assertHeaderMissing('Idempotent-Replayed');

    $order = Order::sole();
    expect($order->user_id)->toBe($user->id)
        ->and($order->status)->toBe(OrderStatus::Pending)
        ->and($order->total_cents)->toBe(5648)
        ->and(OrderItem::count())->toBe(2)
        ->and(CartItem::count())->toBe(0)
        ->and($lamp->fresh()?->stock)->toBe(3)
        ->and($pen->fresh()?->stock)->toBe(7);
});

it('copies name and price, so later product changes do not change the order', function () {
    signIn(User::factory()->create());
    $product = Product::factory()->create(['name' => 'Mug', 'price_cents' => 800, 'stock' => 5]);
    setCart($product, 1)->assertOk();
    $id = placeOrder()->assertCreated()->json('data.id');

    Product::whereKey($product->id)->update(['name' => 'Big mug', 'price_cents' => 9900]);

    $this->getJson("/api/orders/{$id}")->assertOk()
        ->assertJsonPath('data.items.0.product_name', 'Mug')
        ->assertJsonPath('data.items.0.unit_price_cents', 800)
        ->assertJsonPath('data.total_cents', 800);
});

it('shows the new stock in the cached catalogue at once', function () {
    signIn(User::factory()->create());
    $product = Product::factory()->create(['stock' => 5]);
    // Fill the cache with the old stock first.
    $this->getJson("/api/products/{$product->id}")->assertJsonPath('data.stock', 5);
    setCart($product, 2)->assertOk();

    placeOrder()->assertCreated();

    $this->getJson("/api/products/{$product->id}")->assertJsonPath('data.stock', 3);
});

it('changes nothing when one line is short of stock: no order, cart kept, no stock taken', function () {
    signIn(User::factory()->create());
    $first = Product::factory()->create(['stock' => 5]);
    $second = Product::factory()->create(['name' => 'Rare stamp', 'stock' => 2]);
    setCart($first, 2)->assertOk();
    setCart($second, 2)->assertOk();
    // Someone else buys one stamp between adding it to the cart and ordering.
    Product::whereKey($second->id)->update(['stock' => 1]);

    $response = placeOrder()
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');

    expect($response->json('error.fields'))->toBe(["items.{$second->id}" => ['Only 1 left.']])
        ->and(Order::count())->toBe(0)
        ->and(OrderItem::count())->toBe(0)
        ->and(CartItem::count())->toBe(2)
        ->and($first->fresh()?->stock)->toBe(5)
        ->and($second->fresh()?->stock)->toBe(1);
});

it('refuses a cart with a product that was deleted, with 422 naming it', function () {
    signIn(User::factory()->create());
    $kept = Product::factory()->create(['stock' => 5]);
    $gone = Product::factory()->create(['stock' => 5]);
    setCart($kept, 1)->assertOk();
    setCart($gone, 1)->assertOk();
    $gone->delete();

    placeOrder()
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonStructure(['error' => ['fields' => ["items.{$gone->id}"]]]);

    expect(Order::count())->toBe(0)
        ->and($kept->fresh()?->stock)->toBe(5)
        ->and(CartItem::count())->toBe(2);
});

it('refuses an empty cart with 422 CART_EMPTY', function () {
    signIn(User::factory()->create());

    placeOrder()->assertUnprocessable()->assertJsonPath('error.code', 'CART_EMPTY');
    expect(Order::count())->toBe(0);
});

it('does not report refusals as errors (a sell-out is an answer, not a log entry)', function () {
    Exceptions::fake();
    signIn(User::factory()->create());
    $product = Product::factory()->create(['stock' => 1]);

    placeOrder('empty-cart')->assertUnprocessable()->assertJsonPath('error.code', 'CART_EMPTY');
    setCart($product, 1)->assertOk();
    Product::whereKey($product->id)->update(['stock' => 0]);
    placeOrder('sold-out')->assertConflict()->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');

    Exceptions::assertNotReported(RequestRefused::class);
});

it('needs a valid Idempotency-Key header', function (?string $key) {
    signIn(User::factory()->create());
    $product = Product::factory()->create(['stock' => 5]);
    setCart($product, 1)->assertOk();

    $headers = $key === null ? [] : ['Idempotency-Key' => $key];
    $this->postJson('/api/orders', [], $headers)
        ->assertBadRequest()
        ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REQUIRED');
    expect(Order::count())->toBe(0)->and($product->fresh()?->stock)->toBe(5);
})->with([null, '', 'has space', 'semi;colon', str_repeat('a', 65), "trailing-newline\n"]);

it('answers a repeated key with the same order (200, Idempotent-Replayed), taking stock once', function () {
    signIn(User::factory()->create());
    $product = Product::factory()->create(['stock' => 5]);
    setCart($product, 2)->assertOk();

    $id = placeOrder('same-key')->assertCreated()->json('data.id');
    // The cart is filled again: the same key must still not make a second order.
    setCart($product, 1)->assertOk();
    placeOrder('same-key')
        ->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.id', $id);

    expect(Order::count())->toBe(1)
        ->and($product->fresh()?->stock)->toBe(3)
        ->and(CartItem::count())->toBe(1);
});

it('keeps keys per user: the same key from another user is a new order', function () {
    $product = Product::factory()->create(['stock' => 5]);
    signIn(User::factory()->create());
    setCart($product, 1)->assertOk();
    $first = placeOrder('shared-key')->assertCreated()->json('data.id');

    signIn(User::factory()->create());
    setCart($product, 1)->assertOk();
    $second = placeOrder('shared-key')->assertCreated()->json('data.id');

    expect($second)->not->toBe($first)->and($product->fresh()?->stock)->toBe(3);
});

it('answers with the existing order, not 409, when a request with the same key wins the race', function () {
    // Recreates the race deterministically: this request has looked the key up and found
    // nothing; then another request with the same key inserts its order and takes the last unit
    // before this request's own insert runs. The order row is inserted before any stock is
    // taken, so the unique index stops this request before it touches stock, and it answers with
    // the winner's order. (scripts/smoke-orders.sh sends 10 real concurrent requests.)
    $user = signIn(User::factory()->create());
    $product = Product::factory()->create(['stock' => 1]);
    setCart($product, 1)->assertOk();

    $winner = null;
    $fired = false;
    DB::listen(function (QueryExecuted $query) use (&$winner, &$fired, $user, $product) {
        // Once only: the listener's own insert below also mentions idempotency_key.
        if ($fired || ! str_contains($query->sql, 'idempotency_key')) {
            return;
        }
        $fired = true;
        $winner = makeOrder($user);
        $winner->idempotency_key = 'race-key';
        $winner->save();
        Product::whereKey($product->id)->update(['stock' => 0]);
    });

    placeOrder('race-key')
        ->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.id', $winner?->id);

    expect(Order::count())->toBe(1)->and($product->fresh()?->stock)->toBe(0);
});

it('refuses a second order from the same cart with another key', function () {
    signIn(User::factory()->create());
    $product = Product::factory()->create(['stock' => 5]);
    setCart($product, 1)->assertOk();

    placeOrder('first')->assertCreated();
    placeOrder('second')->assertUnprocessable()->assertJsonPath('error.code', 'CART_EMPTY');

    expect(Order::count())->toBe(1)->and($product->fresh()?->stock)->toBe(4);
});

it('limits placing orders to 10 per minute per user', function () {
    signIn(User::factory()->create());
    $product = Product::factory()->create(['stock' => 50]);

    for ($i = 0; $i < 10; $i++) {
        setCart($product, 1)->assertOk();
        placeOrder()->assertCreated();
    }
    setCart($product, 1)->assertOk();
    placeOrder()->assertTooManyRequests()
        ->assertJsonPath('error.code', 'TOO_MANY_ATTEMPTS')
        ->assertHeader('Retry-After');

    expect(Order::count())->toBe(10)->and($product->fresh()?->stock)->toBe(40);
});

it('refuses guests with 401', function () {
    $this->postJson('/api/orders', [], ['Idempotency-Key' => 'k'])->assertUnauthorized();
    $this->getJson('/api/orders')->assertUnauthorized();
});
