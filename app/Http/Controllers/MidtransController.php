<?php

namespace App\Http\Controllers;

use App\Events\OrderPlaced;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\MidtransGateway;
use App\Services\ReceiptPrinter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class MidtransController extends Controller
{
    public function checkout(Request $request, MidtransGateway $midtrans): JsonResponse
    {
        if (! filled(config('midtrans.server_key')) || ! filled(config('midtrans.client_key'))) {
            return response()->json([
                'message' => 'Konfigurasi Midtrans belum lengkap. Isi MIDTRANS_SERVER_KEY dan MIDTRANS_CLIENT_KEY.',
            ], 503);
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'discount_percent' => ['nullable', 'numeric', 'between:0,100'],
            'discount_amount' => ['nullable', 'integer', 'min:0'],
            'tax' => ['nullable', 'integer', 'min:0'],
            'other_fee' => ['nullable', 'integer', 'min:0'],
            'customer_type' => ['nullable', 'string', 'max:50'],
            'customer_contact' => ['nullable', 'string', 'max:30'],
        ]);

        $user = $request->user();
        $order = DB::transaction(function () use ($validated, $user): Order {
            $products = Product::query()
                ->whereIn('id', collect($validated['items'])->pluck('product_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $subtotal = 0;
            $lines = [];

            foreach ($validated['items'] as $item) {
                $product = $products->get($item['product_id']);
                $quantity = (int) $item['quantity'];

                if (! $product || $product->stock < $quantity) {
                    throw ValidationException::withMessages([
                        'items' => $product
                            ? "Stok {$product->name} tidak mencukupi. Tersedia {$product->stock}."
                            : 'Salah satu produk sudah tidak tersedia.',
                    ]);
                }

                $lineSubtotal = $product->price * $quantity;
                $subtotal += $lineSubtotal;
                $lines[] = [
                    'product' => $product,
                    'quantity' => $quantity,
                    'subtotal' => $lineSubtotal,
                ];
            }

            $discountPercent = (float) ($validated['discount_percent'] ?? 0);
            $discountAmount = (int) ($validated['discount_amount'] ?? 0);
            $tax = (int) ($validated['tax'] ?? 0);
            $otherFee = (int) ($validated['other_fee'] ?? 0);
            $percentDiscount = (int) round($subtotal * $discountPercent / 100);
            $total = max(0, $subtotal - $percentDiscount - $discountAmount + $tax + $otherFee);

            if ($total < 1) {
                throw ValidationException::withMessages([
                    'items' => 'Total pembayaran harus lebih dari Rp 0 untuk checkout Midtrans.',
                ]);
            }

            $order = Order::create([
                'user_id' => $user->id,
                'subtotal' => $subtotal,
                'discount_percent' => $discountPercent,
                'discount_amount' => $discountAmount,
                'tax' => $tax,
                'other_fee' => $otherFee,
                'total' => $total,
                'payment_amount' => 0,
                'payment_method' => 'Midtrans',
                'customer_type' => $validated['customer_type'] ?? 'Umum',
                'customer_contact' => $validated['customer_contact'] ?? null,
                'status' => 'pending',
                'stock_reserved' => true,
                'gateway_status' => 'creating',
            ]);
            $order->order_number = 'TRX-'.now()->format('Ymd').'-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT);
            $order->save();

            foreach ($lines as $line) {
                $order->items()->create([
                    'product_id' => $line['product']->id,
                    'product_name' => $line['product']->name,
                    'price' => $line['product']->price,
                    'quantity' => $line['quantity'],
                    'subtotal' => $line['subtotal'],
                ]);

                $line['product']->decrement('stock', $line['quantity']);
            }

            return $order;
        });

        try {
            $snap = $midtrans->createSnapTransaction([
                'transaction_details' => [
                    'order_id' => $order->order_number,
                    'gross_amount' => $order->total,
                ],
                'customer_details' => [
                    'first_name' => $user->name,
                    'email' => $user->email,
                    'phone' => $validated['customer_contact'] ?? null,
                ],
            ]);
        } catch (Throwable $exception) {
            report($exception);
            $this->cancelPendingOrder($order->id, 'token_error');

            return response()->json([
                'message' => 'Midtrans tidak dapat membuat sesi pembayaran. Stok sudah dikembalikan; silakan coba lagi.',
            ], 502);
        }

        $order->update(['gateway_status' => 'pending']);

        return response()->json([
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'total' => $order->total,
            'snap_token' => $snap['token'],
            'status_url' => route('kasir.midtrans.status', $order),
        ], 201);
    }

    public function status(Request $request, Order $order): JsonResponse
    {
        abort_unless((int) $order->user_id === (int) $request->user()->id, 404);

        return response()->json([
            'order_number' => $order->order_number,
            'status' => $order->status,
            'gateway_status' => $order->gateway_status,
            'receipt_url' => $order->status === 'completed'
                ? route('kasir.transaksi.receipt', $order)
                : null,
        ]);
    }

    public function notification(Request $request, MidtransGateway $midtrans, ReceiptPrinter $receiptPrinter): JsonResponse
    {
        $payload = $request->all();
        if (! $midtrans->hasValidSignature($payload)) {
            return response()->json(['message' => 'Signature Midtrans tidak valid.'], 403);
        }

        $orderNumber = $payload['order_id'];
        $grossAmount = number_format((float) $payload['gross_amount'], 2, '.', '');
        $gatewayStatus = (string) ($payload['transaction_status'] ?? 'unknown');
        $transactionId = isset($payload['transaction_id']) ? (string) $payload['transaction_id'] : null;
        $isPaid = $gatewayStatus === 'settlement'
            || ($gatewayStatus === 'capture' && ($payload['fraud_status'] ?? null) === 'accept');
        $isFailed = in_array($gatewayStatus, ['deny', 'cancel', 'expire', 'failure'], true)
            || ($gatewayStatus === 'capture' && ($payload['fraud_status'] ?? null) === 'deny');

        $result = DB::transaction(function () use (
            $orderNumber,
            $grossAmount,
            $gatewayStatus,
            $transactionId,
            $isPaid,
            $isFailed,
        ): array {
            $order = Order::query()
                ->where('order_number', $orderNumber)
                ->lockForUpdate()
                ->first();

            if (! $order) {
                return ['not_found' => true];
            }

            if ($grossAmount !== number_format((float) $order->total, 2, '.', '')) {
                return ['invalid_amount' => true];
            }

            if ($order->status !== 'pending') {
                return ['order' => $order, 'completed_now' => false];
            }

            $order->gateway_status = $gatewayStatus;
            $order->gateway_transaction_id = $transactionId;

            if ($isPaid) {
                $order->status = 'completed';
                $order->payment_amount = $order->total;
                $order->stock_reserved = false;
                $order->save();

                return ['order' => $order, 'completed_now' => true];
            }

            if ($isFailed) {
                $this->releaseReservedStock($order);
                $order->status = 'cancelled';
            }

            $order->save();

            return ['order' => $order, 'completed_now' => false];
        });

        if ($result['not_found'] ?? false) {
            return response()->json(['message' => 'Order Midtrans tidak ditemukan.'], 404);
        }

        if ($result['invalid_amount'] ?? false) {
            return response()->json(['message' => 'Nominal notifikasi tidak sesuai dengan order.'], 422);
        }

        if ($result['completed_now'] ?? false) {
            $order = $result['order'];
            $user = User::query()->find($order->user_id);

            if ($user) {
                try {
                    $receiptPrinter->print($order);
                } catch (Throwable $exception) {
                    report($exception);
                }

                event(new OrderPlaced($order, $user));
            }
        }

        return response()->json(['message' => 'Notifikasi Midtrans berhasil diproses.']);
    }

    private function cancelPendingOrder(int $orderId, string $gatewayStatus): void
    {
        DB::transaction(function () use ($orderId, $gatewayStatus): void {
            $order = Order::query()->lockForUpdate()->find($orderId);
            if (! $order || $order->status !== 'pending') {
                return;
            }

            $this->releaseReservedStock($order);
            $order->status = 'cancelled';
            $order->gateway_status = $gatewayStatus;
            $order->save();
        });
    }

    private function releaseReservedStock(Order $order): void
    {
        if (! $order->stock_reserved) {
            return;
        }

        $items = $order->items()->get();
        $products = Product::query()
            ->whereIn('id', $items->pluck('product_id')->filter())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($items as $item) {
            $product = $products->get($item->product_id);
            if ($product) {
                $product->increment('stock', $item->quantity);
            }
        }

        $order->stock_reserved = false;
    }
}