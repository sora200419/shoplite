<?php

use App\Models\Product;
use App\Models\User;
use App\Support\ProductCatalog;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
| The catalogue is cached (Redis outside tests, the array store here). Every key carries a
| version that each product write bumps after its transaction commits.
*/

function queriesDuring(callable $read): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $read();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('serves a repeated list or product read from the cache, without the database', function () {
    $product = Product::factory()->create();

    expect(queriesDuring(fn () => $this->getJson('/api/products?q=a&sort=price_asc')->assertOk()))->toBeGreaterThan(0)
        ->and(queriesDuring(fn () => $this->getJson('/api/products?q=a&sort=price_asc')->assertOk()))->toBe(0)
        ->and(queriesDuring(fn () => $this->getJson("/api/products/{$product->id}")->assertOk()))->toBeGreaterThan(0)
        ->and(queriesDuring(fn () => $this->getJson("/api/products/{$product->id}")->assertOk()))->toBe(0);
});

it('shows every kind of write at once in the list and on the product', function (callable $write, callable $expect) {
    $product = Product::factory()->create(['name' => 'Before', 'stock' => 5]);
    // Fill the cache first.
    $this->getJson('/api/products')->assertOk();
    $this->getJson("/api/products/{$product->id}")->assertOk();

    $write($this->actingAs(User::factory()->admin()->create()), $product);

    $expect($this->getJson('/api/products')->json('data'), $this->getJson("/api/products/{$product->id}"));
})->with([
    'update' => [
        fn ($as, $p) => $as->patchJson("/api/admin/products/{$p->id}", ['name' => 'After'])->assertOk(),
        function ($list, $show) {
            expect($list[0]['name'])->toBe('After');
            $show->assertJsonPath('data.name', 'After');
        },
    ],
    'stock change' => [
        fn ($as, $p) => $as->postJson("/api/admin/products/{$p->id}/stock", ['delta' => -2])->assertOk(),
        function ($list, $show) {
            expect($list[0]['stock'])->toBe(3);
            $show->assertJsonPath('data.stock', 3);
        },
    ],
    'delete' => [
        fn ($as, $p) => $as->deleteJson("/api/admin/products/{$p->id}")->assertNoContent(),
        function ($list, $show) {
            expect($list)->toBe([]);
            $show->assertNotFound();
        },
    ],
    'create' => [
        fn ($as, $p) => $as->postJson('/api/admin/products', ['name' => 'Brand new', 'price_cents' => 1, 'stock' => 1])->assertCreated(),
        fn ($list, $show) => expect(array_column($list, 'name'))->toBe(['Brand new', 'Before']),
    ],
]);

it('never serves an answer that a slow reader cached after an update committed', function () {
    $product = Product::factory()->create(['name' => 'Old']);
    $catalog = app(ProductCatalog::class);

    // A slow request reads the version and the product before the update commits...
    $version = $catalog->version();
    $stale = $catalog->present($product);

    $this->actingAs(User::factory()->admin()->create())
        ->patchJson("/api/admin/products/{$product->id}", ['name' => 'New'])
        ->assertOk();

    // ...and stores its stale answer only afterwards, under the version it read.
    Cache::put("products:v{$version}:show:{$product->id}", $stale, 300);

    expect($catalog->find($product->id)['name'] ?? null)->toBe('New');
    $this->getJson("/api/products/{$product->id}")->assertJsonPath('data.name', 'New');
});

it('bumps the cache version only when the transaction commits', function () {
    $catalog = app(ProductCatalog::class);
    $before = $catalog->version();

    DB::transaction(function () use ($catalog, $before) {
        $catalog->changed();
        // Not yet: a reader now would still see the old rows, and must cache them as old.
        expect($catalog->version())->toBe($before);
    });
    expect($catalog->version())->toBe($before + 1);

    DB::beginTransaction();
    $catalog->changed();
    DB::rollBack();
    expect($catalog->version())->toBe($before + 1);
});

it('does not cache a missing product, so a new one shows up at once', function () {
    $this->getJson('/api/products/1')->assertNotFound();
    $product = Product::factory()->create();

    $this->getJson("/api/products/{$product->id}")->assertOk();
});

/** Makes the cache refuse to raise the version (Redis down), while reads still work. */
function breakCacheIncrement(): void
{
    Cache::extend('increment-fails', fn () => Cache::repository(new class extends ArrayStore
    {
        public function increment($key, $value = 1)
        {
            throw new RuntimeException('Connection refused');
        }
    }));
    config(['cache.stores.increment-fails' => ['driver' => 'increment-fails']]);
    Cache::setDefaultDriver('increment-fails');
}

it('applies a stock change exactly once and answers 200 when the cache version cannot be raised', function () {
    breakCacheIncrement();
    Log::spy();
    $product = Product::factory()->create(['stock' => 5]);

    $this->actingAs(User::factory()->admin()->create())
        ->postJson("/api/admin/products/{$product->id}/stock", ['delta' => -1])
        ->assertOk()
        ->assertJsonPath('data.stock', 4);

    expect($product->fresh()?->stock)->toBe(4);
    Log::shouldHaveReceived('warning')->once();
});

it('creates exactly one product and answers 201 when the cache version cannot be raised', function () {
    breakCacheIncrement();
    Log::spy();

    $this->actingAs(User::factory()->admin()->create())
        ->postJson('/api/admin/products', ['name' => 'Kettle', 'price_cents' => 1999, 'stock' => 1])
        ->assertCreated();

    expect(Product::count())->toBe(1);
    Log::shouldHaveReceived('warning')->once();
});
