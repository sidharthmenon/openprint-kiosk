<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePrinterRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'color' => ['sometimes', 'boolean'],
            'duplex' => ['sometimes', 'boolean'],
            'sizes' => ['sometimes', 'array'],
            'sizes.*' => ['string', 'max:20'],
            'ppm' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }
}
