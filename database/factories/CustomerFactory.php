<?php

namespace Database\Factories;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Customer>
 */
class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => mb_strtoupper(sprintf('CUST-%s', fake()->unique()->numerify('###??'))),
            'name' => 'PT '.fake()->company(),
            'contact_person' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => fake()->numerify('021-#######'),
            'address' => fake()->address(),
            'tax_id' => fake()->numerify('##.###.###.#-###.000'),
            'payment_terms_days' => 0,
            'credit_limit' => 0,
            'notes' => fake()->sentence(),
            'is_active' => true,
        ];
    }

    public function cod(): static
    {
        return $this->state(fn (array $attributes) => [
            'payment_terms_days' => 0,
            'credit_limit' => 0,
        ]);
    }

    public function withCredit(float $limit, int $days = 30): static
    {
        return $this->state(fn (array $attributes) => [
            'payment_terms_days' => $days,
            'credit_limit' => $limit,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
