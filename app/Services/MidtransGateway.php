<?php

namespace App\Services;

use Midtrans\Snap;
use RuntimeException;

class MidtransGateway
{
    public function createSnapTransaction(array $parameters): array
    {
        $transaction = Snap::createTransaction($parameters);

        if (! filled($transaction->token ?? null) || ! filled($transaction->redirect_url ?? null)) {
            throw new RuntimeException('Respons Snap tidak berisi token atau URL pembayaran.');
        }

        return [
            'token' => $transaction->token,
            'redirect_url' => $transaction->redirect_url,
        ];
    }

    public function hasValidSignature(array $notification): bool
    {
        $orderId = $notification['order_id'] ?? null;
        $statusCode = $notification['status_code'] ?? null;
        $grossAmount = $notification['gross_amount'] ?? null;
        $signature = $notification['signature_key'] ?? null;
        $serverKey = config('midtrans.server_key');

        if ((! is_string($orderId) && ! is_numeric($orderId))
            || (! is_string($statusCode) && ! is_numeric($statusCode))
            || ! is_numeric($grossAmount)
            || ! is_string($signature)
            || ! is_string($serverKey)
            || $serverKey === '') {
            return false;
        }

        $expected = hash('sha512', (string) $orderId.(string) $statusCode.(string) $grossAmount.$serverKey);

        return hash_equals($expected, $signature);
    }
}