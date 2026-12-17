<?php

namespace Database\Factories;

use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => ucfirst(fake()->words(3, true)),
            'description' => fake()->sentence(),
            'price_cents' => fake()->numberBetween(100, 50_000),
            // Factories may set stock directly; requests never can.
            'stock' => fake()->numberBetween(0, 50),
        ];
    }
}
