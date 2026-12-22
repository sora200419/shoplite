<?php

namespace App\Http\Controllers;

use App\Enums\CancelReason;
use App\Enums\OrderStatus;
use App\Exceptions\RequestRefused;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\User;
use App\OpenApi\Fails;
use App\OpenApi\Shapes;
use App\Support\ErrorCode;
use App\Support\IdempotencyKey;
use App\Support\OrderCancellation;
use App\Support\OrderPayment;
use App\Support\OrderPlacement;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Header;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The logged-in user's own orders (routes behind auth:sanctum). Every lookup is limited to the
 * session user's orders, so another user's order answers 404, the same as one that does not
 * exist.
 */
#[Group('Orders', weight: 4)]
class OrderController extends Controller
{
    public const PER_PAGE = 10;

    public function __construct(
        private readonly OrderPlacement $placement,
        private readonly OrderCancellation $cancellation,
        private readonly OrderPayment $payment,
    ) {}

    #[Endpoint(title: 'List own orders', description: '10 per page, newest first.')]
    #[Response(200, type: Shapes::ORDER_PAGE)]
    public function index(Request $request): JsonResponse
    {
        $page = (int) ($request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:10000']])['page'] ?? 1);
        $paginator = Order::query()
            ->where('user_id', $this->user($request)->id)
            ->with('items')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);

        return response()->json([
            'data' => OrderResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    #[Endpoint(title: 'Show an order', description: 'Another user\'s order answers 404, the same as one that does not exist.')]
    #[Fails(404, ErrorCode::NotFound)]
    public function show(Request $request, int $order): OrderResource
    {
        return new OrderResource($this->own($request, $order));
    }

    /**
     * Places the cart as an order. The body is ignored: products and quantities come from the
     * cart, prices from the database, the user from the session.
     */
    #[Endpoint(title: 'Place an order', description: 'Turns the whole cart into an order and takes the stock. The body is ignored: products come from the cart, prices from the database. 201 for a new order, 200 when the key already has one.')]
    #[Fails(400, ErrorCode::IdempotencyKeyRequired)]
    #[Fails(409, ErrorCode::InsufficientStock)]
    #[Fails(422, ErrorCode::CartEmpty)]
    #[Fails(422, ErrorCode::ValidationFailed)]
    #[Header('Idempotent-Replayed', '`true`: this key already placed this order; nothing was done again.', type: 'string', required: true, status: 200)]
    public function store(Request $request): JsonResponse
    {
        $key = IdempotencyKey::from($request, 'order');

        ['order' => $order, 'replayed' => $replayed] = $this->placement->place($this->user($request), $key);
        $response = (new OrderResource($order->load('items')))->response();

        return $replayed
            ? $response->setStatusCode(200)->header('Idempotent-Replayed', 'true')
            : $response->setStatusCode(201);
    }

    /** Safe to repeat: an order that is already cancelled answers 200 as it is. */
    #[Endpoint(title: 'Cancel an order', description: 'Returns the stock. Safe to repeat: an order that is already cancelled answers 200 as it is.')]
    #[Fails(404, ErrorCode::NotFound)]
    #[Fails(409, ErrorCode::OrderNotPending)]
    public function cancel(Request $request, int $order): OrderResource
    {
        $after = $this->cancellation->cancel($this->own($request, $order), CancelReason::Customer);
        if ($after->status === OrderStatus::Paid) {
            throw new RequestRefused(ErrorCode::OrderNotPending, 'This order is paid and can no longer be cancelled.');
        }

        return new OrderResource($after->load('items'));
    }

    /**
     * Pays the order with the mock payment (App\Support\OrderPayment). The body is ignored: the
     * amount is the order's own total and the user comes from the session. Another user's order
     * answers 404 before the key is looked at.
     */
    #[Endpoint(title: 'Pay an order', description: 'A mock payment: no card data, no money. The body is ignored; the amount is the order\'s total. A confirmation email is queued.')]
    #[Fails(400, ErrorCode::IdempotencyKeyRequired)]
    #[Fails(404, ErrorCode::NotFound)]
    #[Fails(409, ErrorCode::OrderNotPending)]
    #[Fails(422, ErrorCode::IdempotencyKeyReused)]
    #[Header('Idempotent-Replayed', '`true`, only when this key already paid this order; nothing was done again.', type: 'string', status: 200)]
    public function pay(Request $request, int $order): JsonResponse
    {
        $found = $this->own($request, $order);
        $key = IdempotencyKey::from($request, 'payment');

        ['order' => $paid, 'replayed' => $replayed] = $this->payment->pay($this->user($request), $found, $key);
        $response = (new OrderResource($paid->load('items')))->response()->setStatusCode(200);

        return $replayed ? $response->header('Idempotent-Replayed', 'true') : $response;
    }

    /** The session user's order with this id, or 404 (also when it belongs to someone else). */
    private function own(Request $request, int $id): Order
    {
        return Order::query()
            ->where('user_id', $this->user($request)->id)
            ->with('items')
            ->findOrFail($id);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
