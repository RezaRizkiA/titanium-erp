<?php

namespace Database\Factories;

use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Warehouse>
 */
class WarehouseFactory extends Factory
{
    protected $model = Warehouse::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => mb_strtoupper(sprintf('WH-%s-%02d', fake()->unique()->lexify('???'), fake()->numberBetween(1, 99))),
            'name' => fake()->city().' Warehouse',
            'address' => fake()->address(),
            'phone' => fake()->numerify('021-#######'),
            'pic_name' => fake()->name(),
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
