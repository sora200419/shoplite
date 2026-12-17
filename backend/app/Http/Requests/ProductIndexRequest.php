<?php

namespace App\Http\Requests;

use App\Support\ProductCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /api/products?q=&sort=&page= (public). */
class ProductIndexRequest extends FormRequest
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
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(ProductCatalog::SORTS)],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ];
    }

    public function search(): ?string
    {
        $q = $this->validated('q');

        return is_string($q) ? trim($q) : null;
    }

    /** @return value-of<ProductCatalog::SORTS> */
    public function sort(): string
    {
        /** @var value-of<ProductCatalog::SORTS>|null $sort */
        $sort = $this->validated('sort');

        return $sort ?? 'newest';
    }

    public function page(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }
}
