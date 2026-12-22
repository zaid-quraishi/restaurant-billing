<?php

// Merchant UPI details for direct QR/link payments (no gateway).
return [
    'id' => env('UPI_ID', ''),          // e.g. yourname@okhdfcbank
    'name' => env('UPI_PAYEE_NAME', 'Merchant'),
];
