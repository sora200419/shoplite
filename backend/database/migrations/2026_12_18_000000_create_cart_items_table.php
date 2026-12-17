<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One product in a user's cart. Prices are not stored here: the cart always shows the current
     * price, and an order copies it at the moment the order is placed.
     */
    public function up(): void
    {
        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Products are soft-deleted, so this key stays valid; the cart marks such a line unavailable.
            $table->foreignId('product_id')->constrained();
            // 1 to 99, checked by App\Http\Requests\SetCartItemRequest.
            $table->unsignedSmallInteger('quantity');
            $table->timestamps();

            $table->unique(['user_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_items');
    }
};
