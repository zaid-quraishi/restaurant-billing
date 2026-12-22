<?php

// Web Push (VAPID) keys identify this server to the browser push services.
// Without them the channel reports itself unavailable and nothing is sent.
return [
    'public_key' => env('VAPID_PUBLIC_KEY'),
    'private_key' => env('VAPID_PRIVATE_KEY'),
    // Contact for push services to reach the operator.
    'subject' => env('VAPID_SUBJECT', 'mailto:owner@example.test'),
];
