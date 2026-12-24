<?php

namespace App\Http\Resources;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An order as the API shows it; mirrored by the `Order` type in frontend/src/types/api.ts.
 * `seconds_left` is counted on the server (0 unless pending), so a wrong clock on the user's
 * device does not change the countdown.
 *
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $pending = $this->status === OrderStatus::Pending;

        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'total_cents' => $this->total_cents,
            /** @format date-time */
            'created_at' => $this->created_at->toIso8601ZuluString(),
            /** @format date-time */
            'expires_at' => $this->expires_at->toIso8601ZuluString(),
            /** @var int */
            'seconds_left' => $pending ? max(0, (int) floor(now()->diffInSeconds($this->expires_at))) : 0,
            /** @format date-time */
            'paid_at' => $this->paid_at?->toIso8601ZuluString(),
            /** @format date-time */
            'cancelled_at' => $this->cancelled_at?->toIso8601ZuluString(),
            'cancel_reason' => $this->cancel_reason?->value,
            'items' => $this->items->map(fn (OrderItem $item): array => [
                'product_id' => $item->product_id,
                'product_name' => $item->product_name,
                'unit_price_cents' => $item->unit_price_cents,
                'quantity' => $item->quantity,
                'line_total_cents' => $item->line_total_cents,
            ])->values()->all(),
        ];
    }
}
