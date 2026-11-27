<x-mail::message>
# Thanks for your order, {{ $order->user->name }}!

We have received order **#{{ $order->id }}** placed on {{ $order->created_at->format('Y-m-d H:i') }} UTC.

<x-mail::table>
| Product | SKU | Qty | Unit price | Line total |
|:--------|:----|----:|-----------:|-----------:|
@foreach ($order->items as $item)
| {{ $item->product_name }} | {{ $item->product_sku }} | {{ $item->quantity }} | {{ $item->unit_price }} | {{ $item->line_total }} |
@endforeach
</x-mail::table>

**Order total: {{ $order->total }}**

Status: {{ ucfirst($order->status->value) }} – please complete payment within 30 minutes, otherwise the order will be cancelled automatically.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
