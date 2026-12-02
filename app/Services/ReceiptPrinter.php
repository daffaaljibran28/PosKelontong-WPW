<?php

namespace App\Services;

use App\Models\Order;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Mike42\Escpos\Printer;
use Mike42\Escpos\PrintConnectors\FilePrintConnector;
use Mike42\Escpos\PrintConnectors\WindowsPrintConnector;

class ReceiptPrinter
{
    public function print(Order $order): array
    {
        $order->loadMissing(['items', 'user']);
        $driver = config('receipt.driver');

        if ($driver === 'pdf') {
            return ['driver' => 'pdf', 'path' => $this->savePdf($order)];
        }

        File::ensureDirectoryExists(config('receipt.directory'));
        $filePath = $this->filePath($order, $driver === 'file' ? 'bin' : 'txt');

        $connector = match ($driver) {
            'file' => new FilePrintConnector($filePath),
            'windows' => new WindowsPrintConnector(config('receipt.printer_name')),
            default => throw new InvalidArgumentException('Driver struk tidak dikenal.'),
        };

        $printer = new Printer($connector);

        try {
            $this->writeReceipt($printer, $order);
        } finally {
            $printer->close();
        }

        return [
            'driver' => $driver,
            'path' => $driver === 'file' ? $filePath : null,
        ];
    }

    public function savePdf(Order $order): string
    {
        $order->loadMissing(['items', 'user']);
        File::ensureDirectoryExists(config('receipt.directory'));

        $paperWidth = max(58, min(80, (int) config('receipt.paper_width_mm', 80))) * 72 / 25.4;
        $paperHeight = max(360, 300 + ($order->items->count() * 76));
        $path = $this->filePath($order, 'pdf');

        Pdf::loadView('kasir.receipt', ['order' => $order])
            ->setPaper([0, 0, $paperWidth, $paperHeight], 'portrait')
            ->save($path);

        return $path;
    }

    private function writeReceipt(Printer $printer, Order $order): void
    {
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->setEmphasis(true);
        $printer->text("TOKO RETAIL MAKMUR\n");
        $printer->setEmphasis(false);
        $printer->text("Jl. Contoh No. 123 - Jember\n");
        $printer->text("{$order->order_number}\n");
        $printer->text($order->created_at->format('d/m/Y H:i')."\n");
        $printer->text("--------------------------------\n");

        $printer->setJustification(Printer::JUSTIFY_LEFT);
        foreach ($order->items as $item) {
            $printer->text($item->product_name."\n");
            $printer->text(sprintf(
                "  %d x Rp %s = Rp %s\n",
                $item->quantity,
                number_format($item->price, 0, ',', '.'),
                number_format($item->subtotal, 0, ',', '.'),
            ));
        }

        $printer->text("--------------------------------\n");
        $printer->text('Subtotal: Rp '.number_format($order->subtotal, 0, ',', '.')."\n");

        if ($order->discount_percent > 0) {
            $percentDiscount = (int) round($order->subtotal * $order->discount_percent / 100);
            $printer->text('Diskon '.rtrim(rtrim(number_format($order->discount_percent, 2, ',', '.'), '0'), ',').'%: -Rp '.number_format($percentDiscount, 0, ',', '.')."\n");
        }

        if ($order->discount_amount > 0) {
            $printer->text('Diskon nominal: -Rp '.number_format($order->discount_amount, 0, ',', '.')."\n");
        }

        if ($order->tax > 0) {
            $printer->text('Pajak / PPN: Rp '.number_format($order->tax, 0, ',', '.')."\n");
        }

        if ($order->other_fee > 0) {
            $printer->text('Biaya lain: Rp '.number_format($order->other_fee, 0, ',', '.')."\n");
        }

        $printer->setEmphasis(true);
        $printer->text('TOTAL: Rp '.number_format($order->total, 0, ',', '.')."\n");
        $printer->setEmphasis(false);
        $printer->text('Bayar ('.$order->payment_method.'): Rp '.number_format($order->payment_amount, 0, ',', '.')."\n");
        $printer->text('Kembalian: Rp '.number_format(max(0, $order->payment_amount - $order->total), 0, ',', '.')."\n");
        $printer->feed(1);
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->text("Terima kasih telah berbelanja.\n\n");
        $printer->cut();
    }

    private function filePath(Order $order, string $extension): string
    {
        $name = $order->id.'-'.Str::slug($order->order_number ?: 'transaksi');

        return rtrim(config('receipt.directory'), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$name.'.'.$extension;
    }
}