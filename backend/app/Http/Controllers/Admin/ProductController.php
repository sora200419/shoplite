<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdjustStockRequest;
use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\OpenApi\Fails;
use App\Support\ApiError;
use App\Support\ErrorCode;
use App\Support\ProductCatalog;
use App\Support\ProductImages;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Product management. Every route here is behind `auth:sanctum` + `can:admin` (routes/api.php).
 * Every write marks the catalogue cache stale after it commits (ProductCatalog::changed).
 */
#[Group('Admin', weight: 5)]
class ProductController extends Controller
{
    public function __construct(
        private readonly ProductCatalog $catalog,
        private readonly ProductImages $images,
    ) {}

    #[Endpoint(title: 'Create a product', description: '`image_key` is the `key` of an upload form whose file has been uploaded.')]
    #[Fails(503, ErrorCode::StorageUnavailable)]
    public function store(StoreProductRequest $request): JsonResponse
    {
        $data = $request->validated();
        $imageKey = $data['image_key'] ?? null;
        // Asks storage before the transaction, so no database lock waits on the network.
        if ($imageKey !== null) {
            $this->images->checkUploaded($imageKey);
        }

        $product = DB::transaction(function () use ($data, $imageKey): Product {
            $product = new Product;
            $product->fill([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'price_cents' => (int) $data['price_cents'],
            ]);
            // Not fillable: set only from validated values.
            $product->stock = (int) $data['stock'];
            $product->image_key = $imageKey;
            $product->save();
            $this->catalog->changed();

            return $product;
        });

        return (new ProductResource($product))->response()->setStatusCode(201);
    }

    #[Endpoint(title: 'Edit a product', description: 'Changes only the fields sent; `image_key: null` removes the image. Sending `stock` is refused (422): use the stock endpoint.')]
    #[Fails(503, ErrorCode::StorageUnavailable)]
    public function update(UpdateProductRequest $request, Product $product): ProductResource
    {
        $data = $request->validated();
        $changesImage = array_key_exists('image_key', $data);
        if ($changesImage && $data['image_key'] !== null) {
            $this->images->checkUploaded($data['image_key']);
        }

        DB::transaction(function () use ($product, $data, $changesImage): void {
            $product->fill(array_intersect_key($data, array_flip(['name', 'description', 'price_cents'])));
            if ($changesImage) {
                $product->image_key = $data['image_key'];
            }
            $product->save();
            $this->catalog->changed();
        });

        return new ProductResource($product->refresh());
    }

    #[Endpoint(title: 'Change the stock', description: 'Adds `delta` (negative to remove) in one atomic update.')]
    #[Fails(409, ErrorCode::InsufficientStock)]
    public function adjustStock(AdjustStockRequest $request, Product $product): JsonResponse
    {
        if (! $this->catalog->adjustStock($product, $request->delta())) {
            return ApiError::response(
                ErrorCode::InsufficientStock,
                'Not possible: this change would take the stock below 0 (or above the maximum). Reload to see the current stock.',
                409,
            );
        }

        return (new ProductResource($product->refresh()))->response();
    }

    #[Endpoint(title: 'Delete a product', description: 'Existing orders keep their copy of the name and price.')]
    public function destroy(Product $product): Response
    {
        DB::transaction(function () use ($product): void {
            // Soft delete: orders (M3) keep pointing at the product.
            $product->delete();
            $this->catalog->changed();
        });

        return response()->noContent();
    }
}
