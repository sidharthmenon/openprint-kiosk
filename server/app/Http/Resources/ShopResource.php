<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Machine;
use App\Support\PusherClientConfig;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Machine */
class ShopResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'machineId' => $this->id,
            'businessName' => $this->business_name,
            'branchTag' => $this->branch_tag,
            'address' => $this->address,
            'phone' => $this->phone,
            'open' => $this->open,
            'autoPaid' => $this->auto_paid,
            'freePrinting' => $this->free_printing,
            'pricing' => $this->pricing,
            'shopUrl' => url("/s/{$this->id}"),
            'posterUrl' => url("/s/{$this->id}/poster"),
            'pusher' => PusherClientConfig::toArray(),
        ];
    }
}
