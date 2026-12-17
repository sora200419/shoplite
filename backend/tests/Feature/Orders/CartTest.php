<?php

use App\Models\CartItem;
use App\Models\Product;
use App\Models\User;

/*
| The cart: only the session user's own lines, quantities 1-99, at most 20 products, never more
| than the current stock, prices always read from the products table.
*/

it('refuses guests with 401', function () {
    $product = Product::factory()->create(['stock' => 5]);

    $this->getJson('/api/cart')->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
    setCart($product, 1)->assertUnauthorized();
    $this->deleteJson("/api/cart/items/{$product->id}")->assertUnauthorized();
    expect(CartItem::count())->toBe(0);
});

it('adds, changes and removes a line, and repeating a call changes nothing', function () {
    signIn(User::factory()->create());
    $product = Product::factory()->create(['stock' => 10, 'price_cents' => 1250]);

    setCart($product, 2)->assertOk()
        ->assertJsonPath('data.items.0.product_id', $product->id)
        ->assertJsonPath('data.items.0.quantity', 2)
        ->assertJsonPath('data.items.0.unit_price_cents', 1250)
        ->assertJsonPath('data.items.0.line_total_cents', 2500)
        ->assertJsonPath('data.items.0.available', true)
        ->assertJsonPath('data.total_cents', 2500)
        ->assertJsonPath('data.item_count', 2);
    setCart($product, 2)->assertOk()->assertJsonPath('data.item_count', 2);
    expect(CartItem::count())->toBe(1);

    setCart($product, 5)->assertOk()->assertJsonPath('data.items.0.quantity', 5);
    expect(CartItem::sole()->quantity)->toBe(5);

    $this->deleteJson("/api/cart/items/{$product->id}")->assertOk()->assertJsonPath('data.items', []);
    $this->deleteJson("/api/cart/items/{$product->id}")->assertOk()->assertJsonPath('data.total_cents', 0);
    expect(CartItem::count())->toBe(0);
});

it('shows the current price, not the price when the line was added', function () {
    signIn(User::factory()->create());
    $product = Product::factory()->create(['stock' => 10, 'price_cents' => 1000]);
    setCart($product, 3)->assertOk();

    Product::whereKey($product->id)->update(['price_cents' => 1500]);

    $this->getJson('/api/cart')->assertOk()
        ->assertJsonPath('data.items.0.unit_price_cents', 1500)
        ->assertJsonPath('data.total_cents', 4500);
});

it('validates the quantity', function (mixed $quantity) {
    signIn(User::factory()->create());
    $product = Product::factory()->create(['stock' => 500]);

    setCart($product, 1)->assertOk();
    $this->putJson("/api/cart/items/{$product->id}", ['quantity' => $quantity])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('quantity', 'error.fields');
    expect(CartItem::sole()->quantity)->toBe(1);
})->with([0, -1, 100, 1.5, 'two', null]);

it('refuses more than the current stock with 422', function () {
    signIn(User::factory()->create());
    $product = Product::factory()->create(['stock' => 3]);
    $empty = Product::factory()->create(['stock' => 0]);

    setCart($product, 4)->assertUnprocessable()->assertJsonPath('error.fields.quantity.0', 'Only 3 in stock.');
    setCart($empty, 1)->assertUnprocessable()->assertJsonPath('error.fields.quantity.0', 'This product is out of stock.');
    setCart($product, 3)->assertOk();
    expect(CartItem::count())->toBe(1);
});

it('holds at most 20 different products, but lines already in it can still change', function () {
    signIn(User::factory()->create());
    $products = Product::factory()->count(21)->create(['stock' => 10]);

    foreach ($products->take(20) as $product) {
        setCart($product, 1)->assertOk();
    }
    setCart($products[20], 1)->assertUnprocessable()->assertJsonValidationErrors('product', 'error.fields');
    setCart($products[0], 2)->assertOk();

    expect(CartItem::count())->toBe(20);
});

it('answers 404 for a deleted, unknown or oversized product id', function () {
    signIn(User::factory()->create());
    $deleted = Product::factory()->create(['stock' => 5]);
    $deleted->delete();

    setCart($deleted, 1)->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
    $this->putJson('/api/cart/items/999999', ['quantity' => 1])->assertNotFound();
    $this->putJson('/api/cart/items/99999999999999999999', ['quantity' => 1])->assertNotFound();
    expect(CartItem::count())->toBe(0);
});

it('keeps a product deleted after it was added, marked unavailable and left out of the total', function () {
    signIn(User::factory()->create());
    $kept = Product::factory()->create(['stock' => 5, 'price_cents' => 700]);
    $gone = Product::factory()->create(['stock' => 5, 'price_cents' => 300]);
    setCart($kept, 1)->assertOk();
    setCart($gone, 2)->assertOk();

    $gone->delete();

    $this->getJson('/api/cart')->assertOk()
        ->assertJsonPath('data.items.1.product_id', $gone->id)
        ->assertJsonPath('data.items.1.available', false)
        ->assertJsonPath('data.total_cents', 700);
    // It can still be removed.
    $this->deleteJson("/api/cart/items/{$gone->id}")->assertOk()->assertJsonCount(1, 'data.items');
});

it('only ever touches the session user\'s own cart', function () {
    $product = Product::factory()->create(['stock' => 10]);
    $alice = User::factory()->create();
    $bob = User::factory()->create();

    signIn($alice);
    setCart($product, 2)->assertOk();

    signIn($bob);
    $this->getJson('/api/cart')->assertOk()->assertJsonPath('data.items', []);
    // A user_id in the body is ignored: this changes Bob's cart, not Alice's.
    $this->putJson("/api/cart/items/{$product->id}", ['quantity' => 7, 'user_id' => $alice->id])->assertOk();
    $this->deleteJson("/api/cart/items/{$product->id}")->assertOk();

    expect(CartItem::where('user_id', $alice->id)->sole()->quantity)->toBe(2)
        ->and(CartItem::where('user_id', $bob->id)->count())->toBe(0);
});

it('limits cart writes to 60 per minute per user', function () {
    signIn(User::factory()->create());
    $product = Product::factory()->create(['stock' => 10]);

    for ($i = 0; $i < 60; $i++) {
        setCart($product, 1)->assertOk();
    }
    setCart($product, 1)->assertTooManyRequests()
        ->assertJsonPath('error.code', 'TOO_MANY_ATTEMPTS')
        ->assertHeader('Retry-After');
});
