<?php

namespace App\Http\Requests;

use App\Support\ProductImages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/admin/uploads: { content_type, size } of the file the browser is about to upload.
 * The size check here only gives an early answer; storage enforces the real limit.
 */
class CreateUploadRequest extends FormRequest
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
            'content_type' => ['required', 'string', Rule::in(array_keys(ProductImages::TYPES))],
            'size' => ['required', 'integer', 'min:1', 'max:'.ProductImages::MAX_BYTES],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'content_type.in' => 'Choose a JPEG, PNG or WebP image.',
            'size.max' => 'The image must be at most 2 MB.',
        ];
    }

    /** @return key-of<ProductImages::TYPES> */
    public function contentType(): string
    {
        /** @var key-of<ProductImages::TYPES> $type */
        $type = $this->validated('content_type');

        return $type;
    }
}
