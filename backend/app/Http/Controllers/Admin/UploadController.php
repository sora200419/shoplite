<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateUploadRequest;
use App\Support\ProductImages;
use Illuminate\Http\JsonResponse;

/**
 * Signs a one-image upload form. The browser then POSTs the file straight to S3 storage with
 * `fields` + the file, and sends the returned `key` when saving the product.
 */
class UploadController extends Controller
{
    public function store(CreateUploadRequest $request, ProductImages $images): JsonResponse
    {
        return response()->json($images->presignUpload($request->contentType()), 201);
    }
}
