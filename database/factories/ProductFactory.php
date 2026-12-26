<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\Product;
use App\Models\Uom;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $purchasePrice = fake()->randomFloat(2, 10000, 500000);

        return [
            'sku' => mb_strtoupper(sprintf('SKU-%s', fake()->unique()->bothify('???-####'))),
            'name' => ucwords(fake()->words(3, true)),
            'category_id' => Category::factory(),
            'uom_id' => Uom::factory(),
            'purchase_price' => $purchasePrice,
            'selling_price' => round($purchasePrice * 1.25, 2),
            'min_stock' => fake()->numberBetween(5, 50),
            'description' => fake()->sentence(),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
