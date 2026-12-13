<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Printer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Printer */
class PrinterResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'printerId' => $this->id,
            'number' => $this->number,
            'name' => $this->name,
            'color' => $this->color,
            'sizes' => $this->sizes ?? [],
            'duplex' => $this->duplex,
            'ppm' => $this->ppm,
            'enabled' => $this->enabled,
            'seen' => $this->seen,
            'lastSeenAt' => $this->last_seen_at?->toIso8601String(),
        ];
    }
}
