<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProductIndexRequest;
use App\OpenApi\Shapes;
use App\Support\ApiError;
use App\Support\ErrorCode;
use App\Support\ProductCatalog;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;

/** The public catalogue: anyone may browse, search and read products (served from the cache). */
#[Group('Catalogue', weight: 2)]
class ProductController extends Controller
{
    public function __construct(private readonly ProductCatalog $catalog) {}

    #[Endpoint(title: 'List products', description: '12 per page; `q` searches the names.')]
    #[Response(200, type: Shapes::PRODUCT_PAGE)]
    public function index(ProductIndexRequest $request): JsonResponse
    {
        return response()->json($this->catalog->search($request->search(), $request->sort(), $request->page()));
    }

    #[Endpoint(title: 'Show a product')]
    #[Response(200, type: Shapes::PRODUCT)]
    public function show(int $product): JsonResponse
    {
        $data = $this->catalog->find($product);

        return $data === null
            ? ApiError::response(ErrorCode::NotFound, 'This product does not exist.', 404)
            : response()->json(['data' => $data]);
    }
}
