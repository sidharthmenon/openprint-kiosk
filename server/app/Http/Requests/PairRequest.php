<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PairRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['code' => ['required', 'string', 'regex:/^\d{6}$/']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['code.regex' => 'The code must be exactly 6 digits.'];
    }
}
