<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProductIndexRequest;
use App\Support\ApiError;
use App\Support\ErrorCode;
use App\Support\ProductCatalog;
use Illuminate\Http\JsonResponse;

/** The public catalogue: anyone may browse, search and read products (served from the cache). */
class ProductController extends Controller
{
    public function __construct(private readonly ProductCatalog $catalog) {}

    public function index(ProductIndexRequest $request): JsonResponse
    {
        return response()->json($this->catalog->search($request->search(), $request->sort(), $request->page()));
    }

    public function show(int $product): JsonResponse
    {
        $data = $this->catalog->find($product);

        return $data === null
            ? ApiError::response(ErrorCode::NotFound, 'This product does not exist.', 404)
            : response()->json(['data' => $data]);
    }
}
