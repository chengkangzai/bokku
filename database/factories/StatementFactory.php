<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Statement;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Statement>
 */
class StatementFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'account_id' => fn (array $attributes) => Account::factory()->create(['user_id' => $attributes['user_id']]),
            'closing_date' => fake()->dateTimeBetween('-6 months')->format('Y-m-d'),
            'closing_balance' => fake()->randomFloat(2, 0, 5000),
            'reference' => fake()->optional()->bothify('STMT-####'),
        ];
    }
}
