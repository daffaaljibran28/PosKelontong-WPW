<?php

return [
    'server_key' => env('MIDTRANS_SERVER_KEY'),
    'client_key' => env('MIDTRANS_CLIENT_KEY'),
    'is_production' => (bool) env('MIDTRANS_IS_PRODUCTION', false),
    'snap_redirect' => (bool) env('MIDTRANS_SNAP_REDIRECT', true),
    'is_sanitized' => (bool) env('MIDTRANS_SANITIZE', true),
    'is_3ds' => (bool) env('MIDTRANS_3DS', true),
];