<?php

declare(strict_types=1);

namespace App\Actions;

use App\Events\ShopChanged;
use App\Models\Machine;

/**
 * Makes a fresh single-use 6-digit code for the shop and signs out any PC paired before,
 * so this is also how a machine is moved to a new PC or cut off.
 */
final class IssuePairingCode
{
    public function __invoke(Machine $machine): string
    {
        do {
            $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        } while ($this->inUse($code));

        $values = [
            'pairing_code' => $code,
            'pairing_expires_at' => now()->addMinutes(config('print.pairing_minutes')),
            'token_hash' => null,
            'paired_at' => null,
        ];

        // Written to the row directly: a stale model whose token_hash still reads null
        // would otherwise skip the column and leave the old PC signed in.
        Machine::query()->whereKey($machine->id)->update($values);
        $machine->forceFill($values)->syncOriginal();

        // Wakes the old PC so its next request is refused right away instead of at its next tick.
        ShopChanged::dispatch($machine->id);

        return $code;
    }

    private function inUse(string $code): bool
    {
        return Machine::query()
            ->where('pairing_code', $code)
            ->where('pairing_expires_at', '>', now())
            ->exists();
    }
}
