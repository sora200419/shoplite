<?php

use App\Enums\CancelReason;
use App\Enums\OrderStatus;
use App\Mail\OrderPaidMail;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\OrderCancellation;
use App\Support\OrderPayment;
use Illuminate\Mail\MailManager;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

/*
| The mock payment (App\Support\OrderPayment). Pay racing a cancel or the expiry scan is made to
| interleave deterministically here with payHook(), which runs the competing request at the exact
| moment between the payment's first lookup and its row lock. scripts/smoke-payment.sh races them
| for real on the running stack.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-03-02 10:00:00'));
    Mail::fake();
});

/**
 * Signs in a new customer whose new order holds 2 of a product with stock 5 (stock 3 left).
 *
 * @return array{0: User, 1: Order, 2: Product}
 */
function customerOrder(): array
{
    $product = Product::factory()->create(['stock' => 5, 'price_cents' => 1250]);
    $user = signIn(User::factory()->create());
    setCart($product, 2)->assertOk();
    $order = Order::findOrFail((int) placeOrder()->assertCreated()->json('data.id'));

    return [$user, $order, $product];
}

/**
 * POST /api/orders/{id}/pay as the signed-in user; no Idempotency-Key header when $key is null.
 *
 * @param  array<string, mixed>  $body
 */
function payOrder(int $id, ?string $key = 'pay-key-1', array $body = []): TestResponse
{
    return test()->postJson("/api/orders/{$id}/pay", $body, $key === null ? [] : ['Idempotency-Key' => $key]);
}

/** Runs $hook between the payment's key lookup and its row lock (OrderPayment::beforeLock). */
function payHook(Closure $hook): void
{
    app()->instance(OrderPayment::class, new class($hook) extends OrderPayment
    {
        public function __construct(private readonly Closure $hook) {}

        protected function beforeLock(Order $order): void
        {
            ($this->hook)($order);
        }
    });
}

it('pays a pending order and queues one confirmation email to its owner', function () {
    [$user, $order] = customerOrder();

    payOrder($order->id)->assertOk()
        ->assertHeaderMissing('Idempotent-Replayed')
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.paid_at', '2026-03-02T10:00:00Z')
        ->assertJsonPath('data.seconds_left', 0)
        ->assertJsonPath('data.total_cents', 2500);

    $order->refresh();
    expect($order->status)->toBe(OrderStatus::Paid)
        ->and($order->payment_key)->toBe('pay-key-1');
    Mail::assertQueuedCount(1);
    Mail::assertQueued(OrderPaidMail::class, fn (OrderPaidMail $mail) => $mail->hasTo($user->email) && $mail->order->id === $order->id);
});

it('answers the same key again with the paid order, unchanged, and no second email', function () {
    [, $order] = customerOrder();
    payOrder($order->id)->assertOk();
    $this->travel(2)->minutes();

    payOrder($order->id)->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.paid_at', '2026-03-02T10:00:00Z');

    Mail::assertQueuedCount(1);
});

it('answers the same key with the paid order after the deadline too (a late "Check again")', function () {
    [, $order] = customerOrder();
    payOrder($order->id)->assertOk();
    $this->travel(20)->minutes();
    Artisan::call('shoplite:cancel-expired-orders');

    payOrder($order->id)->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.status', 'paid');

    Mail::assertQueuedCount(1);
});

it('refuses another key on a paid order with 409, every time', function () {
    [, $order] = customerOrder();
    payOrder($order->id, 'first')->assertOk();

    payOrder($order->id, 'second')->assertStatus(409)->assertJsonPath('error.code', 'ORDER_NOT_PENDING');
    payOrder($order->id, 'second')->assertStatus(409)->assertJsonPath('error.code', 'ORDER_NOT_PENDING');

    expect($order->fresh()?->payment_key)->toBe('first');
    Mail::assertQueuedCount(1);
});

it('refuses a cancelled order with 409 and changes nothing', function () {
    [, $order, $product] = customerOrder();
    $this->postJson("/api/orders/{$order->id}/cancel")->assertOk();

    payOrder($order->id)->assertStatus(409)->assertJsonPath('error.code', 'ORDER_NOT_PENDING');

    $order->refresh();
    expect($order->status)->toBe(OrderStatus::Cancelled)
        ->and($order->paid_at)->toBeNull()
        ->and($order->payment_key)->toBeNull()
        ->and($product->fresh()?->stock)->toBe(5);
    Mail::assertNothingQueued();
});

it('pays an order one second before it expires', function () {
    [, $order] = customerOrder();
    $this->travelTo(Carbon::parse('2026-03-02 10:14:59'));

    payOrder($order->id)->assertOk()->assertJsonPath('data.status', 'paid');
});

it('refuses an order at the second it expires (the expiry scan\'s own boundary), which the scan then cancels', function () {
    [, $order, $product] = customerOrder();
    $this->travelTo(Carbon::parse('2026-03-02 10:15:00'));

    payOrder($order->id)->assertStatus(409)->assertJsonPath('error.code', 'ORDER_NOT_PENDING')
        ->assertJsonPath('error.message', 'This order expired and can no longer be paid.');
    expect($order->fresh()?->status)->toBe(OrderStatus::Pending);

    Artisan::call('shoplite:cancel-expired-orders');
    expect($order->fresh()?->status)->toBe(OrderStatus::Cancelled)
        ->and($product->fresh()?->stock)->toBe(5);
    Mail::assertNothingQueued();
});

it('requires a valid Idempotency-Key', function (?string $key) {
    [, $order] = customerOrder();

    payOrder($order->id, $key)->assertStatus(400)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REQUIRED');

    expect($order->fresh()?->status)->toBe(OrderStatus::Pending);
    Mail::assertNothingQueued();
})->with([
    'missing' => [null],
    'empty' => [''],
    'a space' => ['has space'],
    '65 characters' => [str_repeat('a', 65)],
    'a trailing newline' => ["abc\n"],
]);

it('refuses a key that already paid another order with 422, and keeps answering the first order', function () {
    [$user, $first] = customerOrder();
    $second = makeOrder($user);
    payOrder($first->id, 'shared')->assertOk();

    payOrder($second->id, 'shared')->assertStatus(422)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
    payOrder($first->id, 'shared')->assertOk()->assertHeader('Idempotent-Replayed', 'true');

    expect($second->fresh()?->status)->toBe(OrderStatus::Pending)
        ->and($second->fresh()?->payment_key)->toBeNull();
    Mail::assertQueuedCount(1);
});

it('answers 422, not 500, when a concurrent request pays another order with the same key first', function () {
    [$user, $first] = customerOrder();
    $second = makeOrder($user);
    // The other request passed the same lookup, then committed its payment of $first just before
    // this one takes its lock: only the unique index (user_id, payment_key) can stop this one.
    payHook(function () use ($first): void {
        Order::whereKey($first->id)->update([
            'status' => OrderStatus::Paid->value, 'paid_at' => now(), 'payment_key' => 'shared',
        ]);
    });

    payOrder($second->id, 'shared')->assertStatus(422)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');

    expect($second->fresh()?->status)->toBe(OrderStatus::Pending);
    Mail::assertNothingQueued();
});

it('answers a concurrent request with the same key on the same order as a replay, with one email', function () {
    [, $order] = customerOrder();
    // The other request (same key) paid the order while this one waited for the row lock.
    payHook(function (Order $copy): void {
        Order::whereKey($copy->id)->update([
            'status' => OrderStatus::Paid->value, 'paid_at' => now(), 'payment_key' => 'pay-key-1',
        ]);
    });

    payOrder($order->id)->assertOk()->assertHeader('Idempotent-Replayed', 'true');

    Mail::assertNothingQueued(); // the other request queued its own; this one queued none
});

it('refuses with 409 when the customer cancels between the lookup and the lock; stock returned once', function () {
    [, $order, $product] = customerOrder();
    payHook(fn (Order $copy) => app(OrderCancellation::class)->cancel(Order::findOrFail($copy->id), CancelReason::Customer));

    payOrder($order->id)->assertStatus(409)->assertJsonPath('error.code', 'ORDER_NOT_PENDING');

    $order->refresh();
    expect($order->status)->toBe(OrderStatus::Cancelled)
        ->and($order->paid_at)->toBeNull()
        ->and($product->fresh()?->stock)->toBe(5);
    Mail::assertNothingQueued();
});

it('refuses with 409 when the order expires and the scan cancels it while the payment waits', function () {
    [, $order, $product] = customerOrder();
    payHook(function (): void {
        $this->travelTo(Carbon::parse('2026-03-02 10:15:00'));
        Artisan::call('shoplite:cancel-expired-orders');
    });

    payOrder($order->id)->assertStatus(409)->assertJsonPath('error.code', 'ORDER_NOT_PENDING');

    $order->refresh();
    expect($order->status)->toBe(OrderStatus::Cancelled)
        ->and($order->cancel_reason)->toBe(CancelReason::Expired)
        ->and($product->fresh()?->stock)->toBe(5);
    Mail::assertNothingQueued();
});

it('refuses with 409 when the order expires while the payment waits, before any scan', function () {
    [, $order] = customerOrder();
    payHook(fn () => $this->travelTo(Carbon::parse('2026-03-02 10:15:00')));

    payOrder($order->id)->assertStatus(409)->assertJsonPath('error.code', 'ORDER_NOT_PENDING');

    expect($order->fresh()?->status)->toBe(OrderStatus::Pending);
    Mail::assertNothingQueued();
});

it('keeps a paid order paid when a cancel or the scan acts on a stale pending copy', function () {
    [, $order, $product] = customerOrder();
    $stale = Order::findOrFail($order->id);
    payOrder($order->id)->assertOk();
    $this->travelTo(Carbon::parse('2026-03-02 10:20:00'));

    $after = app(OrderCancellation::class)->cancel($stale, CancelReason::Expired);
    Artisan::call('shoplite:cancel-expired-orders');
    $this->postJson("/api/orders/{$order->id}/cancel")->assertStatus(409)->assertJsonPath('error.code', 'ORDER_NOT_PENDING');

    expect($after->status)->toBe(OrderStatus::Paid)
        ->and($order->fresh()?->status)->toBe(OrderStatus::Paid)
        ->and($product->fresh()?->stock)->toBe(3);
});

it('ignores amount, user and status in the body', function () {
    [$user, $order] = customerOrder();
    $other = User::factory()->create();

    payOrder($order->id, 'pay-key-1', ['amount_cents' => 1, 'total_cents' => 1, 'user_id' => $other->id, 'status' => 'cancelled'])
        ->assertOk()->assertJsonPath('data.total_cents', 2500)->assertJsonPath('data.status', 'paid');

    $order->refresh();
    expect($order->user_id)->toBe($user->id)
        ->and($order->total_cents)->toBe(2500);
});

it('answers 404 for another user\'s order, 401 for a guest and 404 for a 20-digit id', function () {
    [, $order] = customerOrder();

    signIn(User::factory()->create());
    payOrder($order->id)->assertNotFound();
    // Ownership is checked before the key: without one, someone else's order is still 404, not 400.
    payOrder($order->id, null)->assertNotFound();
    payOrder(0)->assertNotFound();
    $this->postJson('/api/orders/12345678901234567890/pay', [], ['Idempotency-Key' => 'k'])->assertNotFound();

    app('auth')->forgetGuards();
    $this->app['auth']->guard('web')->logout();
    $this->postJson("/api/orders/{$order->id}/pay", [], ['Idempotency-Key' => 'k'])->assertUnauthorized();

    expect($order->fresh()?->status)->toBe(OrderStatus::Pending);
    Mail::assertNothingQueued();
});

it('limits payments to 10 per minute per user, replays included', function () {
    [, $order] = customerOrder();

    for ($i = 1; $i <= 10; $i++) {
        payOrder($order->id)->assertOk();
    }
    payOrder($order->id)->assertStatus(429)->assertJsonPath('error.code', 'TOO_MANY_ATTEMPTS');

    $this->travel(61)->seconds();
    payOrder($order->id)->assertOk();
});

it('queues nothing when the payment is rolled back', function () {
    [$user, $order] = customerOrder();

    try {
        DB::transaction(function () use ($user, $order): void {
            app(OrderPayment::class)->pay($user, $order, 'pay-key-1');
            throw new RuntimeException('a later step failed');
        });
    } catch (RuntimeException) {
        // expected
    }

    expect($order->fresh()?->status)->toBe(OrderStatus::Pending);
    Mail::assertNothingQueued();
});

it('still answers 200 and logs a warning when the email cannot be queued', function () {
    [, $order] = customerOrder();
    // A real mailer (not the fake) whose queue connection cannot be reached, as when Redis is down.
    Mail::swap(new MailManager(app()));
    app('queue')->extend('broken', fn () => new class implements ConnectorInterface
    {
        public function connect(array $config)
        {
            throw new RuntimeException("queue down\nsecond line with connection details");
        }
    });
    config(['queue.connections.broken' => ['driver' => 'broken'], 'queue.default' => 'broken']);
    Log::spy();

    payOrder($order->id)->assertOk()->assertJsonPath('data.status', 'paid');

    expect($order->fresh()?->status)->toBe(OrderStatus::Paid);
    Log::shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context) => str_contains($message, 'could not be queued')
            && $context['order_id'] === $order->id
            && $context['error'] === 'RuntimeException: queue down',
    );
});
