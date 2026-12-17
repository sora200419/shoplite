<?php

use App\Enums\CancelReason;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Support\OrderCancellation;
use App\Support\ProductCatalog;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;

/*
| shoplite:cancel-expired-orders cancels pending orders whose expires_at has passed (15 minutes
| after placing) and returns their stock. The scheduler runs it every minute.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-03-02 10:00:00'));
});

it('cancels only pending orders that have expired, returning their stock', function () {
    $product = Product::factory()->create(['stock' => 10]);
    signIn(User::factory()->create());
    setCart($product, 2)->assertOk();
    $old = placeOrder()->assertCreated()->json('data.id');

    $this->travel(10)->minutes();
    setCart($product, 3)->assertOk();
    $young = placeOrder()->assertCreated()->json('data.id');
    setCart($product, 1)->assertOk();
    $byCustomer = placeOrder()->assertCreated()->json('data.id');
    $this->postJson("/api/orders/{$byCustomer}/cancel")->assertOk();
    expect($product->fresh()?->stock)->toBe(5);

    // 10:15:00 is exactly the first order's expiry; the second expires at 10:25.
    $this->travelTo(Carbon::parse('2026-03-02 10:15:00'));
    $this->getJson("/api/orders/{$old}")->assertJsonPath('data.status', 'pending')->assertJsonPath('data.seconds_left', 0);
    $this->getJson("/api/orders/{$young}")->assertJsonPath('data.seconds_left', 600);

    $this->artisan('shoplite:cancel-expired-orders')
        ->expectsOutputToContain('1 found, 1 cancelled, 0 failed')
        ->assertSuccessful();

    expect(Order::findOrFail($old)->status)->toBe(OrderStatus::Cancelled)
        ->and(Order::findOrFail($old)->cancel_reason)->toBe(CancelReason::Expired)
        ->and(Order::findOrFail($young)->status)->toBe(OrderStatus::Pending)
        ->and(Order::findOrFail($byCustomer)->cancel_reason)->toBe(CancelReason::Customer)
        ->and($product->fresh()?->stock)->toBe(7);

    // Running again finds nothing to do.
    $this->artisan('shoplite:cancel-expired-orders')->expectsOutputToContain('0 found')->assertSuccessful();
    expect($product->fresh()?->stock)->toBe(7);
});

it('leaves a paid order alone even after its expiry time', function () {
    $user = User::factory()->create();
    $paid = makeOrder($user, OrderStatus::Paid, now()->subMinute());

    $this->artisan('shoplite:cancel-expired-orders')->expectsOutputToContain('0 found')->assertSuccessful();

    expect($paid->fresh()?->status)->toBe(OrderStatus::Paid);
});

it('keeps going when one order fails, then exits non-zero', function () {
    $user = User::factory()->create();
    $first = makeOrder($user, OrderStatus::Pending, now()->subMinutes(3));
    $broken = makeOrder($user, OrderStatus::Pending, now()->subMinutes(2));
    $last = makeOrder($user, OrderStatus::Pending, now()->subMinute());

    $this->app->instance(OrderCancellation::class, new class($broken->id) extends OrderCancellation
    {
        public function __construct(private readonly int $brokenId)
        {
            parent::__construct(app(ProductCatalog::class));
        }

        public function cancel(Order $order, CancelReason $reason): Order
        {
            if ($order->id === $this->brokenId) {
                throw new RuntimeException('simulated failure');
            }

            return parent::cancel($order, $reason);
        }
    });

    $this->artisan('shoplite:cancel-expired-orders')
        ->expectsOutputToContain('3 found, 2 cancelled, 1 failed')
        ->assertFailed();

    expect($first->fresh()?->status)->toBe(OrderStatus::Cancelled)
        ->and($broken->fresh()?->status)->toBe(OrderStatus::Pending)
        ->and($last->fresh()?->status)->toBe(OrderStatus::Cancelled);
});

it('is scheduled every minute, never overlapping, with a lock that expires after 5 minutes', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'shoplite:cancel-expired-orders'));

    expect($events)->toHaveCount(1);
    /** @var Event $event */
    $event = $events->first();
    expect($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(5);
});
