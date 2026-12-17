<?php

namespace App\Support;

use App\Http\Resources\ProductResource;
use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reading products (through the Redis cache) and the changes that must invalidate it.
 *
 * Every cache key contains a version number. Each product write bumps the version once the
 * transaction has committed, so all older entries are simply never read again. A request that
 * read the database before the commit can only store its stale answer under the old version,
 * which nobody reads any more (tests/Feature/Products/ProductCacheTest.php recreates this race).
 */
final class ProductCatalog
{
    public const PER_PAGE = 12;

    public const SORTS = ['newest', 'price_asc', 'price_desc'];

    /** Largest value of the unsigned INT `products.stock` column. */
    public const MAX_STOCK = 4_294_967_295;

    private const VERSION_KEY = 'products:version';

    private const TTL_SECONDS = 300;

    public function version(): int
    {
        return (int) Cache::get(self::VERSION_KEY, 0);
    }

    /** Makes every cached list and product stale once the current transaction commits. */
    public function changed(): void
    {
        DB::afterCommit(fn () => $this->raiseVersion());
    }

    /**
     * The write has already committed when this runs, so a cache failure must not turn it into an
     * error (the client would retry and apply it twice). Cached answers then stay stale for at
     * most TTL_SECONDS.
     */
    private function raiseVersion(): void
    {
        try {
            Cache::increment(self::VERSION_KEY);
        } catch (Throwable $e) {
            Log::warning('Product cache version not raised; cached products may be stale for up to 5 minutes.', [
                'error' => $e::class.': '.strtok($e->getMessage(), "\n"),
            ]);
        }
    }

    /**
     * One page of products whose name contains $search (taken literally: % and _ match only
     * themselves).
     *
     * @param  value-of<self::SORTS>  $sort
     * @return array{data: list<array<string, mixed>>, meta: array{page: int, last_page: int, total: int}}
     */
    public function search(?string $search, string $sort, int $page): array
    {
        $key = sprintf(
            'products:v%d:list:%s',
            $this->version(),
            md5((string) json_encode([$search, $sort, $page])),
        );

        return Cache::remember($key, self::TTL_SECONDS, function () use ($search, $sort, $page): array {
            $query = Product::query();
            if ($search !== null && $search !== '') {
                $query->where('name', 'like', '%'.addcslashes($search, '\\%_').'%');
            }
            match ($sort) {
                'price_asc' => $query->orderBy('price_cents')->orderBy('id'),
                'price_desc' => $query->orderByDesc('price_cents')->orderBy('id'),
                default => $query->orderByDesc('id'),
            };

            $paginator = $query->paginate(self::PER_PAGE, ['*'], 'page', $page);

            return [
                'data' => array_values(array_map(
                    fn (Product $product): array => $this->present($product),
                    $paginator->items(),
                )),
                'meta' => [
                    'page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'total' => $paginator->total(),
                ],
            ];
        });
    }

    /**
     * One product as the API shows it, or null if there is none (or it was deleted).
     *
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        // A miss (null) is not cached, so a product created later shows up at once.
        return Cache::remember(
            sprintf('products:v%d:show:%d', $this->version(), $id),
            self::TTL_SECONDS,
            function () use ($id): ?array {
                $product = Product::query()->find($id);

                return $product === null ? null : $this->present($product);
            },
        );
    }

    /**
     * Adds $delta (negative to remove) to the stock in one conditional UPDATE, so concurrent
     * changes (admins, orders, cancellations) are never lost. Returns false, changing nothing,
     * when the result would be below 0 or above MAX_STOCK. Stock has no other way to change.
     *
     * Adding includes soft-deleted products: a cancelled order must get its stock back even if the
     * product was deleted meanwhile (otherwise 0 rows change and the order could never be
     * cancelled). Removing never touches a deleted product, so nothing deleted can be sold. Admin
     * routes cannot reach a deleted product at all (route model binding excludes it).
     */
    public function adjustStock(Product $product, int $delta): bool
    {
        $changed = $delta > 0
            ? Product::withTrashed()->whereKey($product->id)
                ->where('stock', '<=', self::MAX_STOCK - $delta)->increment('stock', $delta)
            : Product::query()->whereKey($product->id)
                ->where('stock', '>=', -$delta)->decrement('stock', -$delta);

        if ($changed === 0) {
            return false;
        }

        $this->changed();

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Product $product): array
    {
        return (new ProductResource($product))->resolve();
    }
}
