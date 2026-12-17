<?php

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;

/*
| A user only ever sees and changes their own orders. Another user's order answers 404, the same
| as an order that does not exist, so ids reveal nothing.
*/

it('answers 404 when viewing or cancelling another user\'s order, changing nothing', function () {
    $product = Product::factory()->create(['stock' => 5]);
    signIn(User::factory()->create());
    setCart($product, 2)->assertOk();
    $id = placeOrder()->assertCreated()->json('data.id');

    signIn(User::factory()->create());
    $this->getJson("/api/orders/{$id}")->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
    $this->postJson("/api/orders/{$id}/cancel")->assertNotFound();

    expect(Order::findOrFail($id)->status)->toBe(OrderStatus::Pending)
        ->and($product->fresh()?->stock)->toBe(3);
});

it('answers 404 for an unknown or oversized order id', function () {
    signIn(User::factory()->create());

    $this->getJson('/api/orders/999999')->assertNotFound();
    $this->getJson('/api/orders/99999999999999999999')->assertNotFound();
    $this->postJson('/api/orders/99999999999999999999/cancel')->assertNotFound();
});

it('lists only the user\'s own orders, newest first, 10 per page', function () {
    $other = User::factory()->create();
    makeOrder($other);
    $user = User::factory()->create();
    $ids = [];
    for ($i = 0; $i < 12; $i++) {
        $ids[] = makeOrder($user)->id;
    }
    signIn($user);

    $first = $this->getJson('/api/orders')->assertOk()
        ->assertJsonCount(10, 'data')
        ->assertJsonPath('meta', ['page' => 1, 'last_page' => 2, 'total' => 12]);
    expect($first->json('data.0.id'))->toBe($ids[11]);

    $second = $this->getJson('/api/orders?page=2')->assertOk()->assertJsonCount(2, 'data');
    expect($second->json('data.*.id'))->toBe([$ids[1], $ids[0]]);

    $this->getJson('/api/orders?page=0')->assertUnprocessable();
});
