<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateUploadRequest;
use App\OpenApi\Shapes;
use App\Support\ProductImages;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;

/**
 * Signs a one-image upload form. The browser then POSTs the file straight to S3 storage with
 * `fields` + the file, and sends the returned `key` when saving the product.
 */
#[Group('Admin', weight: 5)]
class UploadController extends Controller
{
    #[Endpoint(title: 'Sign an image upload', description: 'Answers with a form for one image: POST `fields` and then the file, as `file`, to `url` (S3 storage) within `expires_in` seconds. The file never goes through this API. Send `key` as `image_key` when saving the product.')]
    #[Response(201, type: Shapes::UPLOAD_FORM)]
    public function store(CreateUploadRequest $request, ProductImages $images): JsonResponse
    {
        return response()->json($images->presignUpload($request->contentType()), 201);
    }
}
