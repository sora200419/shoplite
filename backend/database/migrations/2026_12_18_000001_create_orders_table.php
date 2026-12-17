<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A placed order. Status moves pending → paid or pending → cancelled, always under a row lock
     * after re-reading the status (App\Support\OrderCancellation). A pending order that is still
     * unpaid at `expires_at` is cancelled by `php artisan shoplite:cancel-expired-orders`.
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            // App\Enums\OrderStatus: pending, paid, cancelled.
            $table->string('status', 16);
            $table->unsignedBigInteger('total_cents');
            // The client's Idempotency-Key header: one key gives at most one order per user.
            $table->string('idempotency_key', 64);
            $table->timestamp('expires_at');
            $table->timestamp('cancelled_at')->nullable();
            // App\Enums\CancelReason: customer, expired.
            $table->string('cancel_reason', 16)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key']);
            // The expiry scan: pending orders whose expires_at has passed.
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
