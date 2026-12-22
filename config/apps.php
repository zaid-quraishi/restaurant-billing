<?php

declare(strict_types=1);

// Per-role "app" identity used by the PWA layer (IconController, ManifestController,
// pwa-meta.blade.php): each staff screen + the storefront can be "installed" as its
// own standalone app, distinct from the underlying users.role enum (owner | cashier |
// kitchen | waiter) — 'floor' and 'storefront' are screens, not login roles (floor is
// reachable by both cashier and waiter; storefront has no auth at all).
return [
    'owner' => ['name' => 'Admin', 'start_url' => '/admin', 'letter' => 'A'],
    'cashier' => ['name' => 'Till', 'start_url' => '/pos', 'letter' => 'T'],
    'kitchen' => ['name' => 'Kitchen', 'start_url' => '/kds', 'letter' => 'K'],
    'waiter' => ['name' => 'Captain', 'start_url' => '/captain', 'letter' => 'C'],
    'floor' => ['name' => 'Floor', 'start_url' => '/floor', 'letter' => 'F'],
    'storefront' => ['name' => 'Shop', 'start_url' => '/', 'letter' => 'S'],
];
