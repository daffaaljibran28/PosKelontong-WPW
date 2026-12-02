<?php

namespace App\Http\Controllers;

use App\Events\OrderPlaced;
use App\Models\Order;
use App\Models\Product;
use App\Services\ReceiptPrinter;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class KasirController extends Controller
{
    public function dashboard(Request $request): View
    {
        return $this->index($request);
    }

    public function index(Request $request): View
    {
        return view('kasir.index', [
            'products' => Product::query()->orderBy('name')->get(),
            'heldOrders' => Order::query()
                ->with('items')
                ->where('user_id', $request->user()->id)
                ->where('status', 'held')
                ->latest()
                ->get(),
        ]);
    }

    public function showHeld(Request $request, Order $order): JsonResponse
    {
        abort_unless((int) $order->user_id === (int) $request->user()->id && $order->status === 'held', 404);

        return response()->json([
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'items' => $order->items->map(fn ($item) => [
                'product_id' => $item->product_id,
                'quantity' => $item->quantity,
            ])->values(),
            'discount_percent' => $order->discount_percent,
            'discount_amount' => $order->discount_amount,
            'tax' => $order->tax,
            'other_fee' => $order->other_fee,
            'payment_method' => $order->payment_method,
            'customer_type' => $order->customer_type,
            'customer_contact' => $order->customer_contact,
        ]);
    }

    public function store(Request $request, ReceiptPrinter $receiptPrinter): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:completed,held'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'payment_amount' => ['nullable', 'required_if:status,completed', 'integer', 'min:0'],
            'order_id' => ['nullable', 'integer', 'exists:orders,id'],
            'discount_percent' => ['nullable', 'numeric', 'between:0,100'],
            'discount_amount' => ['nullable', 'integer', 'min:0'],
            'tax' => ['nullable', 'integer', 'min:0'],
            'other_fee' => ['nullable', 'integer', 'min:0'],
            'payment_method' => ['nullable', 'in:Tunai,QRIS,Debit,Kredit,E-Wallet,Transfer'],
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

                if (! $product) {
                    throw ValidationException::withMessages([
                        'items' => 'Salah satu produk sudah tidak tersedia.',
                    ]);
                }

                if ($validated['status'] === 'completed' && $product->stock < $quantity) {
                    throw ValidationException::withMessages([
                        'items' => "Stok {$product->name} tidak mencukupi. Tersedia {$product->stock}.",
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

            if ($validated['status'] === 'completed' && (int) $validated['payment_amount'] < $total) {
                throw ValidationException::withMessages([
                    'payment_amount' => 'Pembayaran tidak boleh kurang dari total transaksi.',
                ]);
            }

            $order = isset($validated['order_id'])
                ? Order::query()
                    ->where('user_id', $user->id)
                    ->where('status', 'held')
                    ->lockForUpdate()
                    ->find($validated['order_id'])
                : null;

            if (isset($validated['order_id']) && ! $order) {
                throw ValidationException::withMessages([
                    'order_id' => 'Transaksi yang ditahan tidak ditemukan.',
                ]);
            }

            $order ??= Order::create([
                'user_id' => $user->id,
                'total' => $total,
                'payment_amount' => $validated['status'] === 'completed'
                    ? (int) $validated['payment_amount']
                    : 0,
                'status' => $validated['status'],
            ]);

            $order->fill([
                'subtotal' => $subtotal,
                'discount_percent' => $discountPercent,
                'discount_amount' => $discountAmount,
                'tax' => $tax,
                'other_fee' => $otherFee,
                'payment_method' => $validated['payment_method'] ?? 'Tunai',
                'customer_type' => $validated['customer_type'] ?? 'Umum',
                'customer_contact' => $validated['customer_contact'] ?? null,
                'total' => $total,
                'payment_amount' => $validated['status'] === 'completed'
                    ? (int) $validated['payment_amount']
                    : 0,
                'status' => $validated['status'],
            ]);
            $order->order_number ??= 'TRX-'.now()->format('Ymd').'-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT);
            $order->save();
            $order->items()->delete();

            foreach ($lines as $line) {
                $order->items()->create([
                    'product_id' => $line['product']->id,
                    'product_name' => $line['product']->name,
                    'price' => $line['product']->price,
                    'quantity' => $line['quantity'],
                    'subtotal' => $line['subtotal'],
                ]);

                if ($validated['status'] === 'completed') {
                    $line['product']->decrement('stock', $line['quantity']);
                }
            }

            return $order;
        });

        $receiptPrinted = null;
        $receiptDriver = null;

        if ($order->status === 'completed') {
            try {
                $printResult = $receiptPrinter->print($order);
                $receiptPrinted = true;
                $receiptDriver = $printResult['driver'];
            } catch (Throwable $exception) {
                report($exception);
                $receiptPrinted = false;
            }

            event(new OrderPlaced($order, $user));
        }

        $message = $order->status === 'held'
            ? "Transaksi {$order->order_number} ditahan. Event tidak dikirim."
            : "Transaksi {$order->order_number} berhasil disimpan.";

        if ($request->expectsJson()) {
            return response()->json([
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status,
                'total' => $order->total,
                'change_amount' => max(0, $order->payment_amount - $order->total),
                'message' => $message,
                'receipt_printed' => $receiptPrinted,
                'receipt_driver' => $receiptDriver,
                'receipt_message' => $receiptPrinted
                    ? match ($receiptDriver) {
                        'pdf' => 'PDF struk berhasil dibuat.',
                        'file' => 'Simulasi ESC/POS berhasil disimpan.',
                        default => 'Struk berhasil dikirim ke printer.',
                    }
                    : ($receiptPrinted === false ? 'Transaksi tersimpan, tetapi cetak struk gagal.' : null),
                'receipt_url' => $order->status === 'completed'
                    ? route('kasir.transaksi.receipt', $order)
                    : null,
                'receipt_retry_url' => $order->status === 'completed'
                    ? route('kasir.transaksi.print', $order)
                    : null,
            ], 201);
        }

        return back()->with('success', $message);
    }
}
