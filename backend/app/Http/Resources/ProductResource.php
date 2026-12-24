<?php

namespace App\Http\Resources;

use App\Models\Product;
use App\Support\ProductImages;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The product as the API shows it: { id, name, description, price_cents, stock, image_url }.
 * Mirrored by the `Product` type in frontend/src/types/api.ts.
 *
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'price_cents' => $this->price_cents,
            'stock' => $this->stock,
            /** @var string|null */
            'image_url' => app(ProductImages::class)->url($this->image_key),
        ];
    }
}
