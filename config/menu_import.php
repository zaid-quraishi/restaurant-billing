<?php

return [
    // fake: fixed sample menu, no network. vision: OpenRouter, then Mistral.
    'driver' => env('MENU_SCAN_DRIVER', 'fake'),

    // Total decoded image bytes accepted per scan request.
    'max_bytes' => (int) env('MENU_IMPORT_MAX_BYTES', 4 * 1024 * 1024),
];
