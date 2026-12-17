<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Products for sale. Money is in cents; `stock` is unsigned, so it can never go below 0, and
     * it is only changed by atomic conditional updates (App\Support\ProductCatalog::adjustStock).
     * Products are soft-deleted, so orders (M3) keep pointing at them.
     */
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->index();
            $table->text('description')->nullable();
            $table->unsignedInteger('price_cents');
            $table->unsignedInteger('stock')->default(0);
            // Object key in the S3 bucket, e.g. products/{uuid}.png; null when there is no image.
            $table->string('image_key', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
