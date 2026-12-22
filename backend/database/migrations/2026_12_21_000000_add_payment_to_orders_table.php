<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The mock payment (App\Support\OrderPayment). An order is paid at most once: `paid_at` and
     * `payment_key` are set together when it moves pending → paid, under the order's row lock.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('paid_at')->nullable()->after('expires_at');
            // The client's Idempotency-Key of the payment that paid this order. One key pays at
            // most one order per user (a unique index allows any number of NULLs).
            $table->string('payment_key', 64)->nullable()->after('paid_at');

            $table->unique(['user_id', 'payment_key']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'payment_key']);
            $table->dropColumn(['paid_at', 'payment_key']);
        });
    }
};
