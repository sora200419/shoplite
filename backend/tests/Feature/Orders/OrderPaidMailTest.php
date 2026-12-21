<?php

use App\Enums\OrderStatus;
use App\Mail\OrderPaidMail;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Support\OrderPayment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

/*
| The order-paid email: what it says, where it links, and how its queued job retries.
*/

it('names the order, its lines and total, and links to the order page in the SPA', function () {
    config(['shoplite.spa_url' => 'http://localhost:5180/']);
    $this->travelTo(Carbon::parse('2026-03-02 10:00:00'));
    $order = makeOrder(User::factory()->create(), OrderStatus::Paid);
    $order->paid_at = now();
    $order->total_cents = 2500;
    $order->save();
    $item = new OrderItem;
    $item->order_id = $order->id;
    $item->product_id = Product::factory()->create()->id;
    $item->product_name = 'Mug | blue';
    $item->unit_price_cents = 1250;
    $item->quantity = 2;
    $item->line_total_cents = 2500;
    $item->save();

    $mail = new OrderPaidMail(Order::findOrFail($order->id));

    $mail->assertHasSubject("ShopLite order #{$order->id} is paid");
    $mail->assertSeeInHtml("http://localhost:5180/orders/{$order->id}", false);
    // One cell: a "|" in the name does not end it.
    expect(preg_match('#<td[^>]*>Mug (\||&\#124;) blue</td>#', $mail->render()))->toBe(1);
    $mail->assertSeeInHtml('$25.00');
    $mail->assertSeeInText('no money was taken');
});

it('shows a product name as literal text, never as HTML or Markdown', function (string $name) {
    $plain = (new OrderPaidMail(paidOrderNamed('Mug')))->render();
    $mail = new OrderPaidMail(paidOrderNamed($name));
    $html = $mail->render();

    // The same tags as with a plain name: the name added no link, image, emphasis or code.
    foreach (['<a ', '<img', '<strong', '<em>', '<code', '<b>', '<h1', '<td'] as $tag) {
        expect(substr_count($html, $tag))->toBe(substr_count($plain, $tag), "count of {$tag}");
    }
    // The URL may show as text; no link or image may point at it.
    expect(preg_match('#<[a-z][^>]*\s(href|src)\s*=\s*["\']?[^"\'>\s]*evil#i', $html))->toBe(0)
        ->and(html_entity_decode($html, ENT_QUOTES | ENT_HTML5))->toContain(str_replace("\n", ' ', $name));
    $mail->assertSeeInText(str_replace("\n", ' ', $name), false);
})->with([
    'link' => '[Click here](https://evil.example/x)',
    'image' => '![p](https://evil.example/p.png)',
    'autolink' => '<https://evil.example/auto>',
    'html' => '<b>bold</b> <img src=https://evil.example/i>',
    'emphasis and code' => '**loud** _quiet_ `code` # not a heading',
    'line break' => "Mug\n# Heading",
    'entity' => 'Tom &amp; Jerry &#60;3',
]);

it('is retried 3 times in all, after 10 and 60 seconds, each attempt capped at 30 seconds', function () {
    $mail = new OrderPaidMail(new Order);

    expect($mail->tries)->toBe(3)
        ->and($mail->backoff)->toBe([10, 60])
        ->and($mail->timeout)->toBe(30)
        ->and(config('mail.mailers.smtp.timeout'))->toBe(5);
});

/** A saved, paid order with one line whose product is called $name. */
function paidOrderNamed(string $name): Order
{
    $order = makeOrder(User::factory()->create(), OrderStatus::Paid);
    $order->paid_at = now();
    $order->total_cents = 500;
    $order->save();
    $item = new OrderItem;
    $item->order_id = $order->id;
    $item->product_id = Product::factory()->create()->id;
    $item->product_name = $name;
    $item->unit_price_cents = 500;
    $item->quantity = 1;
    $item->line_total_cents = 500;
    $item->save();

    return Order::findOrFail($order->id);
}

it('is queued, never sent during the request', function () {
    Mail::fake();
    $this->travelTo(Carbon::parse('2026-03-02 10:00:00'));
    $user = User::factory()->create();
    $order = makeOrder($user);

    app(OrderPayment::class)->pay($user, $order, 'k');

    Mail::assertQueued(OrderPaidMail::class);
    Mail::assertNothingSent();
});
