<x-mail::message>
# Thank you, your order is paid

Order **#{{ $order->id }}** was paid on {{ $order->paid_at?->toDayDateTimeString() }} (UTC).

{{-- Product names are written as literal text (OrderPaidMail::literal): no HTML, Markdown or extra cells. --}}
<x-mail::table>
| Product | Qty | Total |
| :------ | --: | ----: |
@foreach ($order->items as $item)
| {!! \App\Mail\OrderPaidMail::literal($item->product_name) !!} | {{ $item->quantity }} | ${{ number_format($item->line_total_cents / 100, 2) }} |
@endforeach
| **Total** | | **${{ number_format($order->total_cents / 100, 2) }}** |
</x-mail::table>

<x-mail::button :url="$url">
View your order
</x-mail::button>

This was a test payment: no money was taken.

{{ config('app.name') }}
</x-mail::message>
