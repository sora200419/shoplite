<?php

namespace App\Models;

use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Something for sale.
 *
 * `stock` and `image_key` are deliberately not fillable: stock changes only through the atomic
 * adjustment in App\Support\ProductCatalog (so a concurrent order is never overwritten), and an
 * image key is set only after App\Support\ProductImages has checked the object.
 *
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property int $price_cents
 * @property int $stock
 * @property string|null $image_key
 */
#[Fillable(['name', 'description', 'price_cents'])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory, SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_cents' => 'integer',
            'stock' => 'integer',
        ];
    }
}
