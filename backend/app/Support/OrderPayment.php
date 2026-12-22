<?php

namespace App\Support;

use App\Enums\OrderStatus;
use App\Exceptions\RequestRefused;
use App\Mail\OrderPaidMail;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The mock payment: moves a pending, unexpired order to paid, at most once. One (user,
 * Idempotency-Key) pays at most one order, and the same order with the same key always gets the
 * same answer, however often or concurrently it is sent:
 *
 * - paid with this key → 200 with the order (a replay; no second email)
 * - pending and not expired → paid now → 200, and the confirmation email is queued after commit
 * - cancelled, expired (expires_at <= now, the expiry scan's own boundary) or paid with another
 *   key → 409 ORDER_NOT_PENDING (these states are final, so the answer never changes)
 * - the key already paid another of the user's orders → 422 IDEMPOTENCY_KEY_REUSED
 *
 * Like App\Support\OrderCancellation, it locks the order row and reads the status again before
 * changing anything, so a pay racing a cancel or the expiry scan leaves exactly one outcome.
 *
 * Not final: tests override beforeLock() to run a competing request at the exact moment between
 * the lookup and the lock.
 */
class OrderPayment
{
    /**
     * @param  Order  $order  one of $user's orders (the caller checked ownership); may be stale
     * @return array{order: Order, replayed: bool} `replayed` when this key had already paid it
     *
     * @throws RequestRefused 409 ORDER_NOT_PENDING, 422 IDEMPOTENCY_KEY_REUSED
     */
    public function pay(User $user, Order $order, string $key): array
    {
        $usedElsewhere = Order::query()
            ->where('user_id', $user->id)
            ->where('payment_key', $key)
            ->whereKeyNot($order->id)
            ->exists();
        if ($usedElsewhere) {
            throw $this->keyReused();
        }

        $this->beforeLock($order);

        try {
            // 3 attempts: MySQL may pick this transaction as a deadlock victim.
            return DB::transaction(fn (): array => $this->payLocked($user, $order->id, $key), 3);
        } catch (UniqueConstraintViolationException) {
            // A concurrent request paid ANOTHER of this user's orders with the same key between
            // the lookup above and this update: its update held the unique index entry, this one
            // waited for it and failed once it committed. Nothing here was changed.
            throw $this->keyReused();
        }
    }

    /** A test seam (see the class comment); does nothing in the app. */
    protected function beforeLock(Order $order): void {}

    /**
     * @return array{order: Order, replayed: bool}
     */
    private function payLocked(User $user, int $orderId, string $key): array
    {
        // Lock the row, then read it again: the copy the controller loaded may be stale (a cancel,
        // the expiry scan or another payment may have changed it since).
        $current = Order::query()->whereKey($orderId)->lockForUpdate()->firstOrFail();

        if ($current->status === OrderStatus::Paid && $current->payment_key === $key) {
            return ['order' => $current, 'replayed' => true];
        }
        if ($current->status === OrderStatus::Paid) {
            throw new RequestRefused(ErrorCode::OrderNotPending, 'This order is already paid.');
        }
        if ($current->status === OrderStatus::Cancelled) {
            throw new RequestRefused(ErrorCode::OrderNotPending, 'This order was cancelled and can no longer be paid.');
        }
        // Same boundary as shoplite:cancel-expired-orders (expires_at <= now): an order the scan
        // may cancel is never paid, even if the scan has not reached it yet.
        if ($current->expires_at->lessThanOrEqualTo(now())) {
            throw new RequestRefused(ErrorCode::OrderNotPending, 'This order expired and can no longer be paid.');
        }

        $current->status = OrderStatus::Paid;
        $current->paid_at = now();
        $current->payment_key = $key;
        $current->save();

        // Only after commit: a rolled-back payment never sends an email. Registered once, on the
        // transition, so a replay never queues a second one.
        DB::afterCommit(fn () => $this->queueConfirmation($user, $current));

        return ['order' => $current, 'replayed' => false];
    }

    /**
     * The payment is committed whatever happens here: if the queue (Redis) cannot be reached, the
     * customer still gets 200 and the order is paid; only the email is lost, and the log says so
     * (CLAUDE.md, F-014: an after-commit step that fails never turns a success into an error).
     */
    private function queueConfirmation(User $user, Order $order): void
    {
        try {
            Mail::to($user)->queue(new OrderPaidMail($order));
        } catch (Throwable $e) {
            // Only the class and first line: the full error may carry connection details.
            Log::warning('Order paid, but its confirmation email could not be queued.', [
                'order_id' => $order->id,
                'error' => $e::class.': '.strtok($e->getMessage(), "\n"),
            ]);
        }
    }

    private function keyReused(): RequestRefused
    {
        return new RequestRefused(
            ErrorCode::IdempotencyKeyReused,
            'This Idempotency-Key already paid another order. Send a new key for each payment.',
        );
    }
}
