<?php

namespace App\Http\Controllers;

use App\Enums\CancelReason;
use App\Enums\OrderStatus;
use App\Exceptions\RequestRefused;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\User;
use App\Support\ErrorCode;
use App\Support\OrderCancellation;
use App\Support\OrderPlacement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The logged-in user's own orders (routes behind auth:sanctum). Every lookup is limited to the
 * session user's orders, so another user's order answers 404, the same as one that does not
 * exist.
 */
class OrderController extends Controller
{
    public const PER_PAGE = 10;

    /** The Idempotency-Key header: 1 to 64 letters, digits, "-" or "_" (a UUID fits). */
    // \z, not $: `$` would also accept a trailing newline.
    private const KEY_PATTERN = '/^[A-Za-z0-9_-]{1,64}\z/';

    public function __construct(
        private readonly OrderPlacement $placement,
        private readonly OrderCancellation $cancellation,
    ) {}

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

    public function show(Request $request, int $order): OrderResource
    {
        return new OrderResource($this->own($request, $order));
    }

    /**
     * Places the cart as an order. The body is ignored: products and quantities come from the
     * cart, prices from the database, the user from the session.
     */
    public function store(Request $request): JsonResponse
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new RequestRefused(
                ErrorCode::IdempotencyKeyRequired,
                'Send an Idempotency-Key header (1 to 64 letters, digits, "-" or "_"), new for each order.',
            );
        }

        ['order' => $order, 'replayed' => $replayed] = $this->placement->place($this->user($request), $key);
        $response = (new OrderResource($order->load('items')))->response();

        return $replayed
            ? $response->setStatusCode(200)->header('Idempotent-Replayed', 'true')
            : $response->setStatusCode(201);
    }

    /** Safe to repeat: an order that is already cancelled answers 200 as it is. */
    public function cancel(Request $request, int $order): OrderResource
    {
        $after = $this->cancellation->cancel($this->own($request, $order), CancelReason::Customer);
        if ($after->status === OrderStatus::Paid) {
            throw new RequestRefused(ErrorCode::OrderNotPending, 'This order is paid and can no longer be cancelled.');
        }

        return new OrderResource($after->load('items'));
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
