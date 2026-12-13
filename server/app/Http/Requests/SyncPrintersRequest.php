<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SyncPrintersRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'printers' => ['present', 'array', 'max:100'],
            'printers.*.name' => ['required', 'string', 'max:255', 'distinct'],
            'printers.*.number' => ['required', 'integer', 'min:1'],
            'printers.*.color' => ['sometimes', 'boolean'],
            'printers.*.duplex' => ['sometimes', 'boolean'],
            'printers.*.sizes' => ['sometimes', 'array'],
            'printers.*.sizes.*' => ['string', 'max:20'],
            'printers.*.ppm' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'printers.*.enabled' => ['sometimes', 'boolean'],
        ];
    }
}
