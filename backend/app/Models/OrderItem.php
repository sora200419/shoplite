<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One product line of an order, with the product's name and price copied when the order was
 * placed. Nothing is fillable: App\Support\OrderPlacement sets every column from the database.
 *
 * @property int $id
 * @property int $order_id
 * @property int $product_id
 * @property string $product_name
 * @property int $unit_price_cents
 * @property int $quantity
 * @property int $line_total_cents
 */
class OrderItem extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_price_cents' => 'integer',
            'quantity' => 'integer',
            'line_total_cents' => 'integer',
        ];
    }
}
