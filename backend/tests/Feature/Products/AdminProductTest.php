<?php

use App\Models\Product;
use App\Models\User;

/** Every admin route, with a body that would be valid. */
dataset('admin routes', [
    'upload form' => ['post', '/api/admin/uploads', ['content_type' => 'image/png', 'size' => 100]],
    'create' => ['post', '/api/admin/products', ['name' => 'X', 'price_cents' => 1, 'stock' => 1]],
    'update' => ['patch', '/api/admin/products/{id}', ['name' => 'Y']],
    'stock' => ['post', '/api/admin/products/{id}/stock', ['delta' => 1]],
    'delete' => ['delete', '/api/admin/products/{id}', []],
]);

it('answers 401 to guests on every admin route', function (string $method, string $uri, array $body) {
    $product = Product::factory()->create();

    $this->json($method, str_replace('{id}', (string) $product->id, $uri), $body)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'UNAUTHENTICATED');
})->with('admin routes');

it('answers 403 to customers on every admin route and changes nothing', function (string $method, string $uri, array $body) {
    $product = Product::factory()->create(['name' => 'Original', 'stock' => 3]);

    $this->actingAs(User::factory()->create())
        ->json($method, str_replace('{id}', (string) $product->id, $uri), $body)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'FORBIDDEN');

    expect(Product::count())->toBe(1)
        ->and($product->fresh()?->only(['name', 'stock']))->toBe(['name' => 'Original', 'stock' => 3]);
})->with('admin routes');

it('lets an admin create a product without an image', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->postJson('/api/admin/products', [
            'name' => 'Notebook',
            'description' => 'A5, dotted',
            'price_cents' => 450,
            'stock' => 7,
        ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Notebook')
        ->assertJsonPath('data.price_cents', 450)
        ->assertJsonPath('data.stock', 7)
        ->assertJsonPath('data.image_url', null);

    expect(Product::sole()->only(['name', 'stock']))->toBe(['name' => 'Notebook', 'stock' => 7]);
});

it('validates a new product', function (array $body, string $field) {
    $this->actingAs(User::factory()->admin()->create())
        ->postJson('/api/admin/products', array_merge(['name' => 'N', 'price_cents' => 1, 'stock' => 1], $body))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field, 'error.fields');

    expect(Product::count())->toBe(0);
})->with([
    'no name' => [['name' => ''], 'name'],
    'negative price' => [['price_cents' => -1], 'price_cents'],
    'price with decimals' => [['price_cents' => 1.5], 'price_cents'],
    'negative stock' => [['stock' => -1], 'stock'],
    'name too long' => [['name' => str_repeat('a', 121)], 'name'],
]);

it('lets an admin update name, description and price', function () {
    $product = Product::factory()->create(['name' => 'Old', 'price_cents' => 100]);

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson("/api/admin/products/{$product->id}", ['name' => 'New', 'price_cents' => 250])
        ->assertOk()
        ->assertJsonPath('data.name', 'New')
        ->assertJsonPath('data.price_cents', 250);
});

it('refuses to set stock through an update, leaving it unchanged', function () {
    $product = Product::factory()->create(['stock' => 5]);

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson("/api/admin/products/{$product->id}", ['name' => 'Renamed', 'stock' => 999])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('stock', 'error.fields');

    expect($product->fresh()?->only(['name', 'stock']))->toBe(['name' => $product->name, 'stock' => 5]);
});

it('keeps stock and image_key out of mass assignment', function () {
    $product = Product::create([
        'name' => 'Direct',
        'price_cents' => 100,
        'stock' => 999,
        'image_key' => 'products/not-checked.png',
    ]);

    expect($product->fresh()?->only(['stock', 'image_key']))->toBe(['stock' => 0, 'image_key' => null]);
});

it('soft-deletes a product', function () {
    $product = Product::factory()->create();

    $this->actingAs(User::factory()->admin()->create())
        ->deleteJson("/api/admin/products/{$product->id}")
        ->assertNoContent();

    expect(Product::count())->toBe(0)
        ->and(Product::withTrashed()->count())->toBe(1);
});

it('answers 404 for a deleted or unknown product on admin routes', function () {
    $admin = User::factory()->admin()->create();
    $gone = Product::factory()->create();
    $gone->delete();

    $this->actingAs($admin)->patchJson("/api/admin/products/{$gone->id}", ['name' => 'Back'])
        ->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
    $this->actingAs($admin)->postJson('/api/admin/products/999999/stock', ['delta' => 1])
        ->assertNotFound();
    $this->actingAs($admin)->patchJson('/api/admin/products/99999999999999999999', ['name' => 'Big'])
        ->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
});
