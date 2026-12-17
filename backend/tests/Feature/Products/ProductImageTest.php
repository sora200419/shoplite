<?php

use App\Models\Product;
use App\Models\User;
use App\Support\ProductImages;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
| Before an image key is saved on a product, the API looks at the object in storage. Storage is
| faked here (a local disk standing in for S3); "storage down" points the S3 disk at a closed port.
*/

const IMAGE_KEY = 'products/0b5c2a64-8f0e-4f7b-9d6a-1f2e3d4c5b6a.png';

/** A real 1x1 PNG (the PHP image has no GD, so UploadedFile::fake()->image() is unavailable). */
function pngBytes(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
}

function createWithImage(string $key): TestResponse
{
    return test()->actingAs(User::factory()->admin()->create())->postJson('/api/admin/products', [
        'name' => 'With image',
        'price_cents' => 100,
        'stock' => 1,
        'image_key' => $key,
    ]);
}

it('saves a product with an uploaded image and returns its public URL', function () {
    Storage::fake('s3');
    Storage::disk('s3')->put(IMAGE_KEY, pngBytes());

    createWithImage(IMAGE_KEY)
        ->assertCreated()
        ->assertJsonPath('data.image_url', Storage::disk('s3')->url(IMAGE_KEY));

    expect(Product::sole()->image_key)->toBe(IMAGE_KEY);
});

it('refuses an image key that is missing, not issued by the API, not an image or too big', function (string $key, ?string $content) {
    Storage::fake('s3');
    if ($content !== null) {
        Storage::disk('s3')->put($key, $content);
    }

    createWithImage($key)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('image_key', 'error.fields');

    expect(Product::count())->toBe(0);
})->with([
    'not uploaded' => [IMAGE_KEY, null],
    'key not made by the API' => ['products/../users/secret.png', 'x'],
    'other prefix' => ['avatars/0b5c2a64-8f0e-4f7b-9d6a-1f2e3d4c5b6a.png', fn () => pngBytes()],
    'not an image' => [IMAGE_KEY, '<html>hello</html>'],
    'over 2 MB' => [IMAGE_KEY, fn () => pngBytes().str_repeat("\0", ProductImages::MAX_BYTES)],
]);

it('lets an admin replace and remove the image of a product', function () {
    Storage::fake('s3');
    Storage::disk('s3')->put(IMAGE_KEY, pngBytes());
    $product = Product::factory()->create();
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->patchJson("/api/admin/products/{$product->id}", ['image_key' => IMAGE_KEY])
        ->assertOk()
        ->assertJsonPath('data.image_url', Storage::disk('s3')->url(IMAGE_KEY));
    $this->actingAs($admin)->patchJson("/api/admin/products/{$product->id}", ['image_key' => null])
        ->assertOk()
        ->assertJsonPath('data.image_url', null);
});

it('answers 503 STORAGE_UNAVAILABLE when storage cannot be reached, saving nothing', function () {
    config([
        'filesystems.disks.s3.endpoint' => 'http://127.0.0.1:1',
        'filesystems.disks.s3.key' => 'test-access-key',
        'filesystems.disks.s3.secret' => 'test-secret-key',
        'filesystems.disks.s3.bucket' => 'shoplite',
        'filesystems.disks.s3.retries' => 0,
    ]);
    Storage::forgetDisk('s3');

    createWithImage(IMAGE_KEY)
        ->assertStatus(503)
        ->assertExactJson(['error' => [
            'code' => 'STORAGE_UNAVAILABLE',
            'message' => 'Image storage is not reachable right now. Try again in a minute.',
        ]]);

    expect(Product::count())->toBe(0);
});

it('refuses to put a missing or wrong image on an existing product, changing nothing', function (string $key, ?string $content) {
    Storage::fake('s3');
    if ($content !== null) {
        Storage::disk('s3')->put($key, $content);
    }
    $product = Product::factory()->create(['name' => 'Before', 'image_key' => null]);

    test()->actingAs(User::factory()->admin()->create())
        ->patchJson("/api/admin/products/{$product->id}", ['name' => 'After', 'image_key' => $key])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('image_key', 'error.fields');

    expect($product->fresh()?->only(['name', 'image_key']))->toBe(['name' => 'Before', 'image_key' => null]);
})->with([
    'not uploaded' => [IMAGE_KEY, null],
    'other prefix' => ['avatars/0b5c2a64-8f0e-4f7b-9d6a-1f2e3d4c5b6a.png', fn () => pngBytes()],
    'not an image' => [IMAGE_KEY, '<html>hello</html>'],
    'over 2 MB' => [IMAGE_KEY, fn () => pngBytes().str_repeat("\0", ProductImages::MAX_BYTES)],
]);
