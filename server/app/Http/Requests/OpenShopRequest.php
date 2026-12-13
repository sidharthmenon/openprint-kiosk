<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OpenShopRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['open' => ['required', 'boolean']];
    }
}
