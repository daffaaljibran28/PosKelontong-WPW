<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\ReceiptPrinter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Exception;
use Mike42\Escpos\Printer;
use Mike42\Escpos\PrintConnectors\FilePrintConnector;

class ReceiptController extends Controller
{
    public function show(Request $request, Order $order, ReceiptPrinter $receiptPrinter)
    {
        abort_unless((int) $order->user_id === (int) $request->user()->id && $order->status === 'completed', 404);

        return response()->file($receiptPrinter->savePdf($order), [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$order->order_number.'.pdf"',
        ]);
    }

    public function print(): JsonResponse
    {
        try {
            $connector = new FilePrintConnector(storage_path('app/receipt.txt'));
            $printer = new Printer($connector);

            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->setEmphasis(true);
            $printer->text("TOKO CONTOH\n");
            $printer->setEmphasis(false);
            $printer->text("Jl. Mawar No. 123\n");
            $printer->text("================================\n");

            $printer->setJustification(Printer::JUSTIFY_LEFT);
            $printer->text("Barang A          2 x 5.000\n");
            $printer->text("Barang B          1 x 10.000\n");
            $printer->text("--------------------------------\n");
            $printer->text("Total:            Rp20.000\n");
            $printer->text("================================\n");

            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->text("Terima kasih!\n\n");

            $printer->cut();
            $printer->close();

            return response()->json(['message' => 'Struk berhasil dicetak']);
        } catch (Exception $exception) {
            return response()->json(['error' => $exception->getMessage()], 500);
        }
    }

    public function reprint(Request $request, Order $order, ReceiptPrinter $receiptPrinter): JsonResponse
    {
        abort_unless((int) $order->user_id === (int) $request->user()->id && $order->status === 'completed', 404);

        $result = $receiptPrinter->print($order);
        $message = match ($result['driver']) {
            'pdf' => 'PDF struk berhasil dibuat.',
            'file' => 'Simulasi ESC/POS berhasil disimpan.',
            default => 'Struk berhasil dikirim ke printer.',
        };

        return response()->json([
            'message' => $message,
            'driver' => $result['driver'],
            'path' => $result['path'],
        ]);
    }
}