<?php

namespace App\Models;

use App\Enums\CancelReason;
use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A placed order. Nothing is fillable: `user_id` comes from the session, `total_cents` from the
 * database prices, and `status` changes only in App\Support\OrderCancellation and
 * App\Support\OrderPayment, under a row lock. App\Support\OrderPlacement sets every column
 * explicitly.
 *
 * @property int $id
 * @property int $user_id
 * @property OrderStatus $status
 * @property int $total_cents
 * @property string $idempotency_key
 * @property Carbon $expires_at
 * @property Carbon|null $paid_at
 * @property string|null $payment_key
 * @property Carbon|null $cancelled_at
 * @property CancelReason|null $cancel_reason
 * @property Carbon $created_at
 * @property-read Collection<int, OrderItem> $items
 */
class Order extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'cancel_reason' => CancelReason::class,
            'total_cents' => 'integer',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }
}
