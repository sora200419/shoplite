<?php

namespace App\Support;

use App\Models\CartItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A user's cart. It stores only products and quantities: prices are always read from the products
 * table, here and when an order is placed (App\Support\OrderPlacement).
 */
final class Cart
{
    /** Most different products one cart may hold. */
    public const MAX_LINES = 20;

    /** Most units of one product per cart line (cart_items.quantity). */
    public const MAX_QUANTITY = 99;

    public function __construct(private readonly ProductImages $images) {}

    /**
     * The cart with current prices. A soft-deleted product stays in the cart, marked
     * `available: false`, until the user removes it; it does not count towards the total.
     *
     * @return array{items: list<array<string, mixed>>, total_cents: int, item_count: int}
     */
    public function show(User $user): array
    {
        $lines = CartItem::query()->where('user_id', $user->id)->with('product')->orderBy('id')->get();

        $items = [];
        $total = 0;
        $count = 0;
        foreach ($lines as $line) {
            $product = $line->product;
            $available = ! $product->trashed();
            $lineTotal = $product->price_cents * $line->quantity;
            if ($available) {
                $total += $lineTotal;
            }
            $count += $line->quantity;
            $items[] = [
                'product_id' => $product->id,
                'name' => $product->name,
                'image_url' => $this->images->url($product->image_key),
                'unit_price_cents' => $product->price_cents,
                'quantity' => $line->quantity,
                'line_total_cents' => $lineTotal,
                'stock' => $available ? $product->stock : 0,
                'available' => $available,
            ];
        }

        return ['items' => $items, 'total_cents' => $total, 'item_count' => $count];
    }

    /**
     * Sets the quantity of one product (adds the line if needed). Calling it again with the same
     * quantity changes nothing. The stock check here only helps the user: stock is reserved when
     * the order is placed.
     *
     * @throws ValidationException 20 lines already, or more than the current stock
     */
    public function set(User $user, Product $product, int $quantity): void
    {
        DB::transaction(function () use ($user, $product, $quantity): void {
            // One cart write per user at a time, so two requests cannot both pass the line limit.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $exists = CartItem::query()->where('user_id', $user->id)->where('product_id', $product->id)->exists();
            if (! $exists && CartItem::query()->where('user_id', $user->id)->count() >= self::MAX_LINES) {
                throw ValidationException::withMessages([
                    'product' => 'Your cart can hold at most '.self::MAX_LINES.' different products. Remove one first.',
                ]);
            }

            if ($quantity > $product->stock) {
                throw ValidationException::withMessages([
                    'quantity' => $product->stock === 0
                        ? 'This product is out of stock.'
                        : "Only {$product->stock} in stock.",
                ]);
            }

            CartItem::query()->upsert(
                [[
                    'user_id' => $user->id,
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]],
                ['user_id', 'product_id'],
                ['quantity', 'updated_at'],
            );
        });
    }

    /** Removes one product from the cart; removing it again (or a product never added) is fine. */
    public function remove(User $user, int $productId): void
    {
        CartItem::query()->where('user_id', $user->id)->where('product_id', $productId)->delete();
    }
}
