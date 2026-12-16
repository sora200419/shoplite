<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /api/admin/products. The route itself requires an admin (`can:admin`). */
class StoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            'price_cents' => ['required', 'integer', 'min:0', 'max:100000000'],
            // The starting stock. After creation stock changes only by POST .../stock.
            'stock' => ['required', 'integer', 'min:0', 'max:1000000'],
            'image_key' => ['nullable', 'string', 'max:100'],
        ];
    }
}
