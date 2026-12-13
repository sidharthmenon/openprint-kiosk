<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Models\Machine;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Order> */
class OrderFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'machine_id' => Machine::factory(),
            'status' => OrderStatus::AwaitingPayment,
            'pickup_code' => Str::upper(Str::random(4)),
            'channel_key' => Str::random(32),
            'total_paise' => 400,
        ];
    }

    public function paid(): static
    {
        return $this->state(fn (): array => ['status' => OrderStatus::Paid, 'paid_at' => now()]);
    }
}
