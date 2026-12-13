<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DocumentState;
use App\Models\Document;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Document> */
class DocumentFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'position' => 1,
            'name' => 'Assignment.pdf',
            'path' => 'documents/'.fake()->uuid().'.bin',
            'size_bytes' => 1234,
            'sha256' => hash('sha256', 'x'),
            'color' => 'bw',
            'copies' => 1,
            'sides' => 'single',
            'pages_declared' => 2,
            'state' => DocumentState::AwaitingPayment,
        ];
    }

    public function inState(DocumentState $state): static
    {
        return $this->state(fn (): array => ['state' => $state]);
    }
}
