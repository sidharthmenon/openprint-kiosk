<?php

use App\Models\Machine;
use Illuminate\Support\Facades\Broadcast;

// A shop PC may only listen to its own shop channel. Customer order channels are public (random key).
Broadcast::channel('shop.{id}', fn (Machine $machine, string $id): bool => $machine->id === $id, ['guards' => ['machine']]);
