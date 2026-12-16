<?php

use App\Models\Product;
use App\Models\User;
use App\Support\ProductCatalog;
use Illuminate\Testing\TestResponse;

/*
| Stock changes only by adding a delta in one conditional UPDATE. Real concurrent requests are
| checked against MySQL by scripts/smoke-products.sh; here every rule is checked one at a time.
*/

function adjustStock(Product $product, int $delta): TestResponse
{
    return test()->actingAs(User::factory()->admin()->create())
        ->postJson("/api/admin/products/{$product->id}/stock", ['delta' => $delta]);
}

it('adds and removes stock', function () {
    $product = Product::factory()->create(['stock' => 5]);

    adjustStock($product, 3)->assertOk()->assertJsonPath('data.stock', 8);
    adjustStock($product, -8)->assertOk()->assertJsonPath('data.stock', 0);
    expect($product->fresh()?->stock)->toBe(0);
});

it('refuses a change that would take stock below 0, changing nothing', function () {
    $product = Product::factory()->create(['stock' => 2]);

    adjustStock($product, -3)
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');

    expect($product->fresh()?->stock)->toBe(2);
});

it('refuses a change that would overflow the stock column', function () {
    $product = Product::factory()->create(['stock' => ProductCatalog::MAX_STOCK]);

    adjustStock($product, 1)->assertStatus(409);
    expect($product->fresh()?->stock)->toBe(ProductCatalog::MAX_STOCK);
});

it('applies a mixed sequence exactly, refusing only the impossible step', function () {
    $product = Product::factory()->create(['stock' => 1]);
    $codes = [];
    foreach ([2, -1, -3, -2, 5, -5] as $delta) {
        $codes[] = adjustStock($product, $delta)->status();
    }

    // 1 +2 = 3, -1 = 2, -3 refused, -2 = 0, +5 = 5, -5 = 0
    expect($codes)->toBe([200, 200, 409, 200, 200, 200])
        ->and($product->fresh()?->stock)->toBe(0);
});

it('starts from the stock in the database, not the copy the request loaded', function () {
    $product = Product::factory()->create(['stock' => 5]);
    $stale = Product::findOrFail($product->id);
    // Another request (or, from M3, an order) changes stock after $stale was loaded.
    Product::whereKey($product->id)->update(['stock' => 1]);

    expect(app(ProductCatalog::class)->adjustStock($stale, -2))->toBeFalse()
        ->and($product->fresh()?->stock)->toBe(1);
});

it('validates the delta', function (mixed $delta) {
    $product = Product::factory()->create(['stock' => 5]);

    test()->actingAs(User::factory()->admin()->create())
        ->postJson("/api/admin/products/{$product->id}/stock", ['delta' => $delta])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('delta', 'error.fields');
    expect($product->fresh()?->stock)->toBe(5);
})->with([0, 'ten', 1.5, 1_000_001, null]);
