<?php

return [
    // Vision models for menu scanning, used only with MENU_SCAN_DRIVER=vision.
    'openrouter' => [
        'key' => env('OPENROUTER_API_KEY'),
        'vision_model' => env('OPENROUTER_VISION_MODEL', 'qwen/qwen3-vl-32b-instruct'),
        'base_url' => env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'),
    ],

    'mistral' => [
        'key' => env('MISTRAL_API_KEY'),
        'vision_model' => env('MISTRAL_VISION_MODEL', 'pixtral-12b-2409'),
    ],
];
