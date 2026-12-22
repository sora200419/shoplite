<?php

namespace App\Support;

use App\Enums\CancelReason;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Cancels a pending order and returns its stock, exactly once. Customers (POST
 * /api/orders/{id}/cancel) and the expiry scan (shoplite:cancel-expired-orders) both come here.
 * App\Support\OrderPayment takes the same row lock and re-reads the status the same way, and
 * refuses an order whose expires_at has passed, so a pay and a cancel never both succeed.
 *
 * Not final, so tests can make one cancellation fail.
 */
class OrderCancellation
{
    public function __construct(private readonly ProductCatalog $catalog) {}

    /**
     * Returns the order as it is afterwards. If it was no longer pending (already cancelled, or
     * paid), nothing changes and it is returned as it is.
     *
     * @throws RuntimeException returning the stock would exceed ProductCatalog::MAX_STOCK (only if
     *                          an admin added nearly 4.3 billion meanwhile); nothing changes and
     *                          the next expiry scan tries again
     */
    public function cancel(Order $order, CancelReason $reason): Order
    {
        return DB::transaction(function () use ($order, $reason): Order {
            // Lock the row, then read the status again: the copy passed in may be stale (another
            // request or the scan may have cancelled it, or a payment paid it, since it was loaded).
            $current = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($current->status !== OrderStatus::Pending) {
                return $current;
            }

            $items = $current->items()->reorder()->orderBy('product_id')->get();
            // Deleted products too: their stock is still returned (ProductCatalog::adjustStock).
            $products = Product::withTrashed()->whereIn('id', $items->pluck('product_id'))->get()->keyBy('id');
            foreach ($items as $item) {
                $product = $products->get($item->product_id);
                if ($product === null || ! $this->catalog->adjustStock($product, $item->quantity)) {
                    throw new RuntimeException(
                        "Order {$current->id} not cancelled: stock of product {$item->product_id} could not be returned (above the maximum).",
                    );
                }
            }

            $current->status = OrderStatus::Cancelled;
            $current->cancelled_at = now();
            $current->cancel_reason = $reason;
            $current->save();

            return $current;
        }, 3);
    }
}
