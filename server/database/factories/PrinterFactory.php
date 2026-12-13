<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Machine;
use App\Models\Printer;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Printer> */
class PrinterFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'machine_id' => Machine::factory(),
            'number' => 1,
            'name' => fake()->unique()->word().' LaserJet',
            'color' => false,
            'duplex' => true,
            'sizes' => ['A4'],
            'ppm' => 20,
            'enabled' => true,
            'seen' => true,
            'last_seen_at' => now(),
        ];
    }
}
