<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Machine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Uses up a pairing code and issues the PC's long-lived token. Only the token's sha256 is stored.
 */
final class PairMachine
{
    /** @return array{0: Machine, 1: string} the machine and the plain token */
    public function __invoke(string $code): array
    {
        return DB::transaction(function () use ($code): array {
            $machine = Machine::query()
                ->where('pairing_code', $code)
                ->where('pairing_expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if ($machine === null) {
                throw ValidationException::withMessages(['code' => 'That code is wrong or has expired']);
            }

            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

            $machine->forceFill([
                'pairing_code' => null,
                'pairing_expires_at' => null,
                'token_hash' => hash('sha256', $token),
                'paired_at' => now(),
                'last_heartbeat_at' => now(),
            ])->save();

            return [$machine, $token];
        });
    }
}
