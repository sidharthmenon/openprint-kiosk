<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Machine;
use App\Models\Printer;
use Illuminate\Support\Collection;

/**
 * Upserts the agent's OS printer list by name (SRS 7.11). Known printers keep the operator's
 * capability flags; printers missing from the list stay but are marked not seen (INV-01).
 */
final class SyncPrinters
{
    /**
     * @param  list<array{name: string, number: int, color?: bool, duplex?: bool, sizes?: list<string>, ppm?: int, enabled?: bool}>  $printers
     * @return Collection<int, Printer>
     */
    public function __invoke(Machine $machine, array $printers): Collection
    {
        $names = array_column($printers, 'name');

        foreach ($printers as $printer) {
            $existing = $machine->printers()->where('name', $printer['name'])->first();
            $seen = ['number' => $printer['number'], 'seen' => true, 'last_seen_at' => now()];

            $existing
                ? $existing->update($seen)
                : $machine->printers()->create($seen + [
                    'name' => $printer['name'],
                    'color' => $printer['color'] ?? true,
                    'duplex' => $printer['duplex'] ?? true,
                    'sizes' => $printer['sizes'] ?? ['A4'],
                    'ppm' => $printer['ppm'] ?? 20,
                    'enabled' => $printer['enabled'] ?? true,
                ]);
        }

        $machine->printers()->whereNotIn('name', $names)->update(['seen' => false]);

        return $machine->printers()->get();
    }
}
