<?php

namespace App\Http\Requests;

use App\Support\Cart;
use Illuminate\Foundation\Http\FormRequest;

/** PUT /api/cart/items/{product}: { quantity } sets the line to that many (1-99). */
class SetCartItemRequest extends FormRequest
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
            'quantity' => ['required', 'integer', 'min:1', 'max:'.Cart::MAX_QUANTITY],
        ];
    }

    public function quantity(): int
    {
        return (int) $this->validated('quantity');
    }
}
