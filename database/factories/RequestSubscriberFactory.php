<?php

namespace Database\Factories;

use App\Models\RequestSubscriber;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RequestSubscriber>
 */
class RequestSubscriberFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'email' => fake()->unique()->safeEmail(),
            'locale' => 'en',
            'ip_hash' => hash('sha256', fake()->ipv4()),
        ];
    }
}
