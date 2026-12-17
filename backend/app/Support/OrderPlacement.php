<?php

namespace App\Support;

use App\Enums\OrderStatus;
use App\Exceptions\RequestRefused;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Turns a user's cart into an order, reserving the stock. One (user, Idempotency-Key) gives at
 * most one order, however often or concurrently it is sent.
 *
 * The order of the steps is what makes this safe; see place() and create().
 */
final class OrderPlacement
{
    public function __construct(private readonly ProductCatalog $catalog) {}

    /**
     * @return array{order: Order, replayed: bool} `replayed` when the key already had an order
     *
     * @throws RequestRefused empty cart, a product no longer sold, or not enough stock
     */
    public function place(User $user, string $key): array
    {
        $existing = $this->find($user, $key);
        if ($existing !== null) {
            return ['order' => $existing, 'replayed' => true];
        }

        try {
            // 3 attempts: MySQL may pick this transaction as a deadlock victim (e.g. several
            // requests with one key waiting on an order row that then rolls back).
            $order = DB::transaction(fn (): Order => $this->create($user, $key), 3);
        } catch (UniqueConstraintViolationException) {
            // A request with the same key inserted its order first: its insert held the unique
            // index entry, this insert waited for it and failed once it committed. The whole
            // transaction (including any stock taken) is rolled back; answer with that order.
            $order = $this->find($user, $key)
                ?? throw new LogicException('The order that won the idempotency key race is missing.');

            return ['order' => $order, 'replayed' => true];
        }

        return ['order' => $order, 'replayed' => false];
    }

    private function find(User $user, string $key): ?Order
    {
        return Order::query()->where('user_id', $user->id)->where('idempotency_key', $key)->first();
    }

    private function create(User $user, string $key): Order
    {
        // 1. The order row comes FIRST. A concurrent request with the same key waits on this
        //    row's unique index entry until this transaction ends, so it never touches stock and
        //    gets the same order (above). If stock were taken first, it would find the stock
        //    gone and answer 409 instead of the order.
        $order = new Order;
        $order->user_id = $user->id;
        $order->idempotency_key = $key;
        $order->status = OrderStatus::Pending;
        $order->total_cents = 0;
        $order->expires_at = now()->addMinutes((int) config('shoplite.order_ttl_minutes', 15));
        $order->save();

        // 2. Lock this user's cart. A concurrent order with ANOTHER key waits here, then finds the
        //    cart empty (deleted below) and is refused, so one cart never becomes two orders.
        $lines = CartItem::query()
            ->where('user_id', $user->id)
            ->orderBy('product_id')
            ->lockForUpdate()
            ->get();
        if ($lines->isEmpty()) {
            throw new RequestRefused(ErrorCode::CartEmpty, 'Your cart is empty. Add a product first.');
        }

        $products = Product::withTrashed()->whereIn('id', $lines->pluck('product_id'))->get()->keyBy('id');

        $gone = [];
        foreach ($lines as $line) {
            $product = $products->get($line->product_id);
            if ($product === null || $product->trashed()) {
                $gone["items.{$line->product_id}"] = ['This product is no longer sold. Remove it from your cart.'];
            }
        }
        if ($gone !== []) {
            throw new RequestRefused(ErrorCode::ValidationFailed, 'Some products in your cart are no longer sold.', $gone);
        }

        // 3. Take the stock in product id order (a fixed lock order, so two orders never wait on
        //    each other), only through the conditional update. Any line short of stock throws,
        //    and the whole transaction, including stock already taken, is rolled back.
        $total = 0;
        foreach ($lines as $line) {
            /** @var Product $product */
            $product = $products->get($line->product_id);
            if (! $this->catalog->adjustStock($product, -$line->quantity)) {
                $left = (int) Product::query()->whereKey($product->id)->value('stock');
                throw new RequestRefused(
                    ErrorCode::InsufficientStock,
                    "Not enough stock for {$product->name}: {$left} left. Change the quantity and try again.",
                    ["items.{$product->id}" => [$left === 0 ? 'Out of stock.' : "Only {$left} left."]],
                );
            }

            // Name and price come from the database row, never from the request.
            $item = new OrderItem;
            $item->order_id = $order->id;
            $item->product_id = $product->id;
            $item->product_name = $product->name;
            $item->unit_price_cents = $product->price_cents;
            $item->quantity = $line->quantity;
            $item->line_total_cents = $product->price_cents * $line->quantity;
            $item->save();
            $total += $item->line_total_cents;
        }

        $order->total_cents = $total;
        $order->save();
        CartItem::query()->where('user_id', $user->id)->delete();

        // The product cache is made stale after commit by adjustStock (ProductCatalog::changed).
        return $order;
    }
}
