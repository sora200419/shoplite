<?php

namespace App\Http\Controllers;

use App\Http\Requests\SetCartItemRequest;
use App\Models\Product;
use App\Models\User;
use App\OpenApi\Shapes;
use App\Support\Cart;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The logged-in user's own cart (routes behind auth:sanctum). The user always comes from the
 * session; every answer is the whole cart.
 */
#[Group('Cart', weight: 3)]
class CartController extends Controller
{
    public function __construct(private readonly Cart $cart) {}

    #[Endpoint(title: 'Show the cart', description: 'With current prices. A product deleted since it was added has `available: false` and is not in the total.')]
    #[Response(200, type: Shapes::CART)]
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->cart->show($this->user($request))]);
    }

    /** A deleted or unknown product is 404 (route model binding leaves out soft-deleted ones). */
    #[Endpoint(title: 'Set a quantity', description: 'Adds the product or changes its quantity; answers with the whole cart.')]
    #[Response(200, type: Shapes::CART)]
    public function update(SetCartItemRequest $request, Product $product): JsonResponse
    {
        $user = $this->user($request);
        $this->cart->set($user, $product, $request->quantity());

        return response()->json(['data' => $this->cart->show($user)]);
    }

    /** Takes the id, not the model, so a line whose product was deleted can still be removed. */
    #[Endpoint(title: 'Remove a product', description: 'Safe to repeat; answers with the whole cart.')]
    #[Response(200, type: Shapes::CART)]
    public function destroy(Request $request, int $product): JsonResponse
    {
        $user = $this->user($request);
        $this->cart->remove($user, $product);

        return response()->json(['data' => $this->cart->show($user)]);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
