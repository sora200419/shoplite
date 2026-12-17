<?php

namespace App\Console\Commands;

use App\Enums\CancelReason;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Support\OrderCancellation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cancels every pending order whose expires_at has passed and returns its stock. The scheduler
 * runs it every minute (routes/console.php), so an order is cancelled at most about a minute
 * after it expires. One order that fails is logged and skipped; it never stops the others.
 */
class CancelExpiredOrders extends Command
{
    protected $signature = 'shoplite:cancel-expired-orders';

    protected $description = 'Cancel unpaid orders past their expiry time and return their stock';

    public function handle(OrderCancellation $cancellation): int
    {
        $ids = Order::query()
            ->where('status', OrderStatus::Pending)
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->pluck('id');

        $cancelled = 0;
        $failed = 0;
        foreach ($ids as $id) {
            try {
                $order = Order::query()->find($id);
                if ($order === null) {
                    continue;
                }
                // cancel() re-reads the status under a lock: an order the customer cancelled (or
                // M4 paid) since the list above was read is left alone.
                $after = $cancellation->cancel($order, CancelReason::Expired);
                if ($after->cancel_reason === CancelReason::Expired && $after->status === OrderStatus::Cancelled) {
                    $cancelled++;
                }
            } catch (Throwable $e) {
                $failed++;
                Log::error('Expired order not cancelled; the next run tries again.', [
                    'order_id' => $id,
                    'error' => $e::class.': '.strtok($e->getMessage(), "\n"),
                ]);
            }
        }

        $message = "Expired orders: {$ids->count()} found, {$cancelled} cancelled, {$failed} failed.";
        if ($failed > 0) {
            $this->error($message.' See the log for each failure.');

            return self::FAILURE;
        }
        $this->info($message);

        return self::SUCCESS;
    }
}
