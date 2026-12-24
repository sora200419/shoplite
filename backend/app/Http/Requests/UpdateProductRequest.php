<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** PATCH /api/admin/products/{id}: only the fields sent are changed. */
class UpdateProductRequest extends FormRequest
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
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'price_cents' => ['sometimes', 'required', 'integer', 'min:0', 'max:100000000'],
            // null removes the image.
            'image_key' => ['sometimes', 'nullable', 'string', 'max:100'],
            // Overwriting stock would lose concurrent changes (and orders, from M3 on).
            /** @ignoreParam */
            'stock' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'stock.prohibited' => 'Stock cannot be set here. Add or remove stock with POST /api/admin/products/{id}/stock.',
        ];
    }
}
