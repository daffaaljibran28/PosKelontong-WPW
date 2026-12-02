<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Struk {{ $order->order_number }}</title>
    <style>
        @page { margin: 8px; }
        body { margin: 0; padding: 8px; color: #17211f; font: 12px/1.4 "Courier New", monospace; }
        .receipt { width: 100%; margin: 0 auto; }
        .center { text-align: center; }
        h1 { margin: 0; font: 700 18px Georgia, serif; }
        .muted { color: #596663; }
        hr { border: 0; border-top: 1px dashed #7c8784; margin: 12px 0; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 3px 0; vertical-align: top; }
        .right { text-align: right; white-space: nowrap; }
        .item-name { padding-top: 8px; }
        .totals td { padding-top: 5px; }
        .grand-total { font-size: 16px; font-weight: 700; }
    </style>
</head>
<body>
    <article class="receipt">
        <header class="center">
            <h1>TOKO RETAIL MAKMUR</h1>
            <div class="muted">Jl. Contoh No. 123 · Jember</div>
            <div class="muted">{{ $order->order_number }}</div>
            <div class="muted">{{ $order->created_at->format('d/m/Y H:i') }} · {{ $order->user->name }}</div>
        </header>
        <hr>
        <table>
            @foreach ($order->items as $item)
                <tr><td class="item-name" colspan="2">{{ $item->product_name }}</td></tr>
                <tr>
                    <td>{{ $item->quantity }} × Rp {{ number_format($item->price, 0, ',', '.') }}</td>
                    <td class="right">Rp {{ number_format($item->subtotal, 0, ',', '.') }}</td>
                </tr>
            @endforeach
        </table>
        <hr>
        <table class="totals">
            <tr><td>Subtotal</td><td class="right">Rp {{ number_format($order->subtotal, 0, ',', '.') }}</td></tr>
            @if ($order->discount_percent > 0)
                <tr><td>Diskon {{ number_format($order->discount_percent, 2, ',', '.') }}%</td><td class="right">- Rp {{ number_format((int) round($order->subtotal * $order->discount_percent / 100), 0, ',', '.') }}</td></tr>
            @endif
            @if ($order->discount_amount > 0)
                <tr><td>Diskon nominal</td><td class="right">- Rp {{ number_format($order->discount_amount, 0, ',', '.') }}</td></tr>
            @endif
            @if ($order->tax > 0)<tr><td>Pajak / PPN</td><td class="right">Rp {{ number_format($order->tax, 0, ',', '.') }}</td></tr>@endif
            @if ($order->other_fee > 0)<tr><td>Biaya lain</td><td class="right">Rp {{ number_format($order->other_fee, 0, ',', '.') }}</td></tr>@endif
            <tr class="grand-total"><td>Total</td><td class="right">Rp {{ number_format($order->total, 0, ',', '.') }}</td></tr>
            <tr><td>Bayar · {{ $order->payment_method }}</td><td class="right">Rp {{ number_format($order->payment_amount, 0, ',', '.') }}</td></tr>
            <tr><td>Kembalian</td><td class="right">Rp {{ number_format(max(0, $order->payment_amount - $order->total), 0, ',', '.') }}</td></tr>
        </table>
        <hr>
        <p class="center">Terima kasih telah berbelanja.</p>
    </article>
</body>
</html>