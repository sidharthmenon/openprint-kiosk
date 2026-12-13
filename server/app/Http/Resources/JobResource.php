<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Document — one job-list entry (SRS 9.1) */
class JobResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        // Jobs are only listed to the shop PC that owns them, so its settings apply.
        $machine = $request->user('machine');

        return [
            'orderId' => $this->order_id,
            'docId' => $this->id,
            'name' => $this->name,
            'held' => false,
            'sizeBytes' => $this->size_bytes,
            'sha256' => $this->sha256,
            'pagesDeclared' => $this->pages_declared,
            'settings' => [
                'color' => $this->color,
                'copies' => $this->copies,
                'sides' => $this->sides,
                'pageRange' => $this->page_range,
                'separatorsBefore' => $machine->separators_before,
                'separatorsAfter' => $machine->separators_after,
            ],
            'printerName' => $this->when($this->printer_name !== null, $this->printer_name),
        ];
    }
}
