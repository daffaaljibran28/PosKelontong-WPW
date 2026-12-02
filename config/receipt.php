<?php

return [
    'driver' => env('RECEIPT_DRIVER', 'pdf'),
    'printer_name' => env('RECEIPT_PRINTER_NAME', 'POS-58'),
    'directory' => env('RECEIPT_DIRECTORY', storage_path('app/receipts')),
    'paper_width_mm' => (int) env('RECEIPT_PAPER_WIDTH_MM', 80),
];