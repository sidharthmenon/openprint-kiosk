<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Document */
class DocumentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'docId' => $this->id,
            'position' => $this->position,
            'name' => $this->name,
            'state' => $this->state->value,
            'stateLabel' => $this->state->label(),
            'color' => $this->color,
            'copies' => $this->copies,
            'sides' => $this->sides,
            'pageRange' => $this->page_range,
            'pagesDeclared' => $this->pages_declared,
            'pagesPrinted' => $this->pages_printed,
            'totalPages' => $this->total_pages,
            'printedPages' => $this->printed_pages,
            'printerName' => $this->printer_name,
            'reason' => $this->reason,
        ];
    }
}
