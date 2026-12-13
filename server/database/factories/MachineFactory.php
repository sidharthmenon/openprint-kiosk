<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Machine;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Machine> */
class MachineFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'business_name' => fake()->company(),
            'branch_tag' => 'main',
            'pricing' => ['bw_single' => 200, 'bw_double' => 300, 'color_single' => 1000, 'color_double' => 1800],
            'auto_paid' => false,
        ];
    }

    /** Paired with a known token, open and online. Factories are unguarded, so token_hash can be set. */
    public function paired(string $token = 'test-token'): static
    {
        return $this->state(fn (): array => [
            'token_hash' => hash('sha256', $token),
            'paired_at' => now(),
            'open' => true,
            'last_heartbeat_at' => now(),
        ]);
    }
}
