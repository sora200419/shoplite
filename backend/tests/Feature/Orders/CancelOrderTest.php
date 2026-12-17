<?php

use App\Enums\CancelReason;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\OrderCancellation;
use App\Support\ProductCatalog;
use Illuminate\Support\Carbon;

/*
| Cancelling returns the stock exactly once: the order row is locked and its status read again
| before anything changes. Customer cancels and the expiry scan race on the real stack in
| scripts/smoke-orders.sh.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-03-02 10:00:00'));
});

/** Signs in a new customer who orders $quantity of $product; returns the order id. */
function orderOf(Product $product, int $quantity): int
{
    signIn(User::factory()->create());
    setCart($product, $quantity)->assertOk();

    return (int) placeOrder()->assertCreated()->json('data.id');
}

it('cancels the user\'s pending order and returns its stock', function () {
    $product = Product::factory()->create(['stock' => 5]);
    $id = orderOf($product, 2);
    expect($product->fresh()?->stock)->toBe(3);

    $this->postJson("/api/orders/{$id}/cancel")->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancel_reason', 'customer')
        ->assertJsonPath('data.cancelled_at', '2026-03-02T10:00:00Z')
        ->assertJsonPath('data.seconds_left', 0);

    expect($product->fresh()?->stock)->toBe(5);
});

it('answers a second cancel with 200 and the order as it is, returning stock only once', function () {
    $product = Product::factory()->create(['stock' => 5]);
    $id = orderOf($product, 2);

    $this->postJson("/api/orders/{$id}/cancel")->assertOk();
    $this->postJson("/api/orders/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

    expect($product->fresh()?->stock)->toBe(5);
});

it('reads the status again under the lock, so a stale copy cannot return stock twice', function () {
    $product = Product::factory()->create(['stock' => 5]);
    $id = orderOf($product, 2);
    // Two requests (a customer and the expiry scan) loaded the same pending order.
    $first = Order::findOrFail($id);
    $second = Order::findOrFail($id);

    app(OrderCancellation::class)->cancel($first, CancelReason::Customer);
    $after = app(OrderCancellation::class)->cancel($second, CancelReason::Expired);

    expect($after->status)->toBe(OrderStatus::Cancelled)
        ->and($after->cancel_reason)->toBe(CancelReason::Customer)
        ->and($product->fresh()?->stock)->toBe(5);
});

it('refuses to cancel a paid order with 409 ORDER_NOT_PENDING', function () {
    $product = Product::factory()->create(['stock' => 5]);
    $id = orderOf($product, 2);
    Order::whereKey($id)->update(['status' => OrderStatus::Paid->value]);

    $this->postJson("/api/orders/{$id}/cancel")->assertStatus(409)->assertJsonPath('error.code', 'ORDER_NOT_PENDING');

    expect(Order::findOrFail($id)->status)->toBe(OrderStatus::Paid)
        ->and($product->fresh()?->stock)->toBe(3);
});

it('returns the stock even when the product was deleted after the order', function () {
    $product = Product::factory()->create(['stock' => 5]);
    $id = orderOf($product, 2);
    $product->delete();

    $this->postJson("/api/orders/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

    expect(Product::withTrashed()->findOrFail($product->id)->stock)->toBe(5);
});

it('changes nothing when the stock cannot be returned (above the maximum)', function () {
    $product = Product::factory()->create(['stock' => 5]);
    $id = orderOf($product, 2);
    Product::whereKey($product->id)->update(['stock' => ProductCatalog::MAX_STOCK]);

    expect(fn () => app(OrderCancellation::class)->cancel(Order::findOrFail($id), CancelReason::Expired))
        ->toThrow(RuntimeException::class);

    expect(Order::findOrFail($id)->status)->toBe(OrderStatus::Pending)
        ->and($product->fresh()?->stock)->toBe(ProductCatalog::MAX_STOCK);
});
