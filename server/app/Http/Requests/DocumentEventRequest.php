<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DocumentEventRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return match ($this->route('event')) {
            'progress' => [
                'pagesPrinted' => ['required', 'integer', 'min:0'],
                'totalPages' => ['required', 'integer', 'min:0'],
            ],
            'printed' => [
                'pages' => ['required', 'integer', 'min:0'],
                'printerName' => ['nullable', 'string', 'max:255'],
            ],
            'failed', 'missing' => ['reason' => ['required', 'string', 'max:1000']],
            default => [],
        };
    }
}
