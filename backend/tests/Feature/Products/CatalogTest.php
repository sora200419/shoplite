<?php

use App\Models\Product;
use App\Support\ProductCatalog;

it('lists products for guests, newest first, 12 per page', function () {
    $products = Product::factory()->count(13)->create();

    $this->getJson('/api/products')
        ->assertOk()
        ->assertJsonCount(ProductCatalog::PER_PAGE, 'data')
        ->assertJsonPath('data.0.id', $products->last()->id)
        ->assertJsonPath('meta', ['page' => 1, 'last_page' => 2, 'total' => 13]);

    $this->getJson('/api/products?page=2')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $products->first()->id);
});

it('shows a product in the API shape', function () {
    $product = Product::factory()->create(['name' => 'Desk lamp', 'price_cents' => 2599, 'stock' => 4]);

    $this->getJson("/api/products/{$product->id}")
        ->assertOk()
        ->assertExactJson(['data' => [
            'id' => $product->id,
            'name' => 'Desk lamp',
            'description' => $product->description,
            'price_cents' => 2599,
            'stock' => 4,
            'image_url' => null,
        ]]);
});

it('searches names case-insensitively, taking % and _ literally', function () {
    Product::factory()->create(['name' => 'Blue Mug']);
    Product::factory()->create(['name' => '100% Cotton Shirt']);
    Product::factory()->create(['name' => 'Red_Cap']);

    $names = fn (string $q) => collect($this->getJson('/api/products?q='.urlencode($q))->assertOk()->json('data'))
        ->pluck('name')->all();

    expect($names('mug'))->toBe(['Blue Mug'])
        ->and($names('%'))->toBe(['100% Cotton Shirt'])
        ->and($names('_'))->toBe(['Red_Cap'])
        ->and($names('nothing like this'))->toBe([]);
});

it('sorts by price both ways', function () {
    $cheap = Product::factory()->create(['price_cents' => 100]);
    $dear = Product::factory()->create(['price_cents' => 900]);
    $middle = Product::factory()->create(['price_cents' => 500]);

    $ids = fn (string $sort) => collect($this->getJson("/api/products?sort={$sort}")->json('data'))->pluck('id')->all();

    expect($ids('price_asc'))->toBe([$cheap->id, $middle->id, $dear->id])
        ->and($ids('price_desc'))->toBe([$dear->id, $middle->id, $cheap->id])
        ->and($ids('newest'))->toBe([$middle->id, $dear->id, $cheap->id]);
});

it('hides deleted products from the list and the detail page', function () {
    $kept = Product::factory()->create();
    $gone = Product::factory()->create();
    $gone->delete();

    $this->getJson('/api/products')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $kept->id);
    $this->getJson("/api/products/{$gone->id}")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');
});

it('rejects a bad sort, page or search', function (string $query, string $field) {
    $this->getJson("/api/products?{$query}")
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors($field, 'error.fields');
})->with([
    'unknown sort' => ['sort=cheapest', 'sort'],
    'page 0' => ['page=0', 'page'],
    'page not a number' => ['page=abc', 'page'],
    'search too long' => ['q='.str_repeat('a', 101), 'q'],
]);

it('answers 404, not 500, for an id too big to be a product', function (string $id) {
    $this->getJson("/api/products/{$id}")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'NOT_FOUND');
})->with([
    'just above PHP_INT_MAX' => ['9223372036854775808'],
    '20 digits' => ['99999999999999999999'],
]);
