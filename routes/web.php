<?php

declare(strict_types=1);

use App\Http\Controllers\AuthController;
use App\Http\Controllers\FloorController;
use App\Http\Controllers\IconController;
use App\Http\Controllers\KdsController;
use App\Http\Controllers\KotController;
use App\Http\Controllers\ManifestController;
use App\Http\Controllers\MenuController;
use App\Http\Controllers\MenuImportController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\TransactionExportController;
use App\Models\Customer;
use App\Models\RestaurantTable;
use Illuminate\Support\Facades\Route;

// Constrain id-style params so a garbage value 404s at the router instead of
// reaching Postgres and failing on a type cast.
Route::pattern('order', '[0-9]{1,18}');
Route::pattern('item', '[0-9]{1,18}');
Route::pattern('kot', '[0-9]{1,18}');
Route::pattern('phone', '[0-9]{1,15}');
Route::pattern('uuid', '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}');

// ---- Public customer storefront (no login) ----
Route::view('/', 'storefront')->name('home');
Route::view('/menu', 'storefront');
Route::view('/cart', 'storefront');
Route::view('/checkout', 'storefront');
Route::view('/about', 'storefront');
Route::view('/contact', 'storefront');
Route::view('/order/{uuid}', 'storefront');

// "Install as app": every screen links to its own per-role manifest, built per
// request from the current branding. Public, because the browser fetches it without
// a session, like sw.js.
Route::get('/manifest.webmanifest', [ManifestController::class, 'show'])
    ->defaults('role', 'storefront')
    ->middleware('throttle:120,1')->name('pwa.manifest');
Route::get('/manifest/{role}.webmanifest', [ManifestController::class, 'show'])
    ->middleware('throttle:120,1')->name('pwa.manifest.role');

// Generated per-role app icon; the constraints 404 any other role or size.
Route::get('/app-icon/{role}-{size}.png', [IconController::class, 'show'])
    ->where('role', implode('|', array_keys(config('apps'))))
    ->where('size', '32|192|512')
    ->middleware('throttle:120,1')->name('app.icon');

Route::get('/shop/api/menu', [ShopController::class, 'menu'])->middleware('throttle:120,1');
Route::get('/shop/api/content', [ShopController::class, 'content'])->middleware('throttle:120,1');
Route::post('/shop/api/orders', [ShopController::class, 'placeOrder'])->middleware('throttle:5,10');
Route::get('/shop/api/orders/{uuid}', [ShopController::class, 'orderStatus'])->middleware('throttle:120,1');
Route::post('/shop/api/orders/{uuid}/report-paid', [ShopController::class, 'reportPaid'])->middleware('throttle:30,1');
Route::post('/shop/api/contact', [ShopController::class, 'contact'])->middleware('throttle:30,1');

// Branded staff/admin login — redirects each role to its own screen.
Route::get('/login', [AuthController::class, 'show'])->name('login');
// 5/min per account + IP and 30/min per IP, see AppServiceProvider.
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');

Route::middleware('auth')->group(function () {
    // Role-gated screens (owner passes every role check).
    Route::get('/pos', fn () => view('pos'))->middleware('role:cashier');
    Route::get('/kds', fn () => view('kds'))->middleware('role:kitchen');
    Route::get('/captain', fn () => view('captain'))->middleware('role:waiter');
    Route::get('/floor', fn () => view('floor'))->middleware('role:cashier,waiter');
    Route::get('/orders/{order}/receipt', [ReceiptController::class, 'show'])
        ->name('orders.receipt')->middleware('role:cashier');
    Route::get('/orders/{order}/kot', [KotController::class, 'show'])
        ->name('orders.kot')->middleware('role:cashier,kitchen');
    Route::get('/kots/{kot}', [KotController::class, 'showKot'])
        ->name('kots.show')->middleware('role:cashier,kitchen');

    // Owner-only export and print of the transaction history. Plain GET routes, so
    // print can open in its own tab. Throttled: each one walks the orders table.
    Route::get('/transactions/export', [TransactionExportController::class, 'download'])
        ->name('transactions.export')->middleware('role:owner', 'throttle:20,1');
    Route::get('/transactions/print', [TransactionExportController::class, 'print'])
        ->name('transactions.print')->middleware('role:owner', 'throttle:60,1');

    // Owner-only: AI menu import wizard (React island).
    Route::get('/menu-import', [MenuImportController::class, 'show'])->middleware('role:owner');
    // Up to 6 photos are scanned one request at a time, each with its own retry.
    Route::post('/menu-import/scan', [MenuImportController::class, 'scan'])->middleware('role:owner', 'throttle:10,1');
    Route::post('/menu-import/commit', [MenuImportController::class, 'commit'])->middleware('role:owner', 'throttle:3,1');

    // Owner-only: first-run onboarding wizard (React island).
    Route::prefix('welcome')->middleware(['role:owner', 'throttle:120,1'])->group(function () {
        Route::get('/', [OnboardingController::class, 'show']);
        Route::get('/state', [OnboardingController::class, 'state']);
        Route::post('/logo', [OnboardingController::class, 'uploadLogo']);
        Route::post('/theme', [OnboardingController::class, 'chooseAccent']);
        Route::post('/business', [OnboardingController::class, 'saveBusiness']);
        Route::post('/staff', [OnboardingController::class, 'createStaff']);
        Route::post('/step', [OnboardingController::class, 'markStep']);
        Route::post('/finish', [OnboardingController::class, 'finish']);
        Route::post('/dismiss', [OnboardingController::class, 'dismiss'])->name('onboarding.dismiss');
    });

    // Shared JSON APIs (any authenticated staff), throttled per user. 300/min leaves
    // room for several screens on one shared login, each polling every 3-5 seconds.
    Route::middleware('throttle:300,1')->group(function () {
        Route::get('/api/menu', [MenuController::class, 'index']);
        Route::get('/api/tables', fn () => RestaurantTable::where('is_active', true)->orderBy('name')->get());

        // POS (cashier) AND captain (waiter) both create/append/hydrate the shared per-table bill.
        Route::post('/api/orders', [OrderController::class, 'store'])->middleware('role:cashier,waiter');
        Route::post('/api/orders/{order}/items', [OrderController::class, 'addItems'])->middleware('role:cashier,waiter');
        // The static /history path MUST precede the /{order} wildcard — otherwise
        // "history" would be bound as an order id.
        Route::get('/api/orders/history', [OrderController::class, 'history'])->middleware('role:cashier');
        Route::get('/api/orders/{order}', [OrderController::class, 'show'])->middleware('role:cashier,waiter');
        Route::get('/api/floor', [FloorController::class, 'index'])->middleware('role:cashier,waiter');

        // POS-only reads.
        Route::get('/api/open-orders', [OrderController::class, 'openOrders'])->middleware('role:cashier');

        // Owner-device web-push registration (Notifications settings page).
        // Owner-only: pushes carry money alerts, so a staff device must never
        // be able to register itself as a recipient.
        Route::post('/api/push/subscribe', [PushSubscriptionController::class, 'store'])->middleware('role:owner');
        Route::delete('/api/push/subscribe', [PushSubscriptionController::class, 'destroy'])->middleware('role:owner');

        // Cashier money-mutating actions.
        Route::post('/api/orders/{order}/settle', [OrderController::class, 'settle'])->middleware('role:cashier');
        Route::post('/api/orders/{order}/discount', [OrderController::class, 'discount'])->middleware('role:cashier');
        Route::post('/api/orders/{order}/void', [OrderController::class, 'void'])->middleware('role:cashier');
        Route::delete('/api/orders/{order}/items/{item}', [OrderController::class, 'voidItem'])->middleware('role:cashier');
        Route::post('/api/orders/{order}/items/{item}/reduce', [OrderController::class, 'reduceItem'])->middleware('role:cashier');
        Route::post('/api/orders/{order}/transfer', [OrderController::class, 'transfer'])->middleware('role:cashier');
        Route::post('/api/orders/{order}/merge', [OrderController::class, 'merge'])->middleware('role:cashier');
        Route::post('/api/orders/{order}/split', [OrderController::class, 'split'])->middleware('role:cashier');
        Route::get('/api/orders/{order}/kots', [OrderController::class, 'kots'])->middleware('role:cashier');
        Route::post('/api/kots/{kot}/cancel', [OrderController::class, 'cancelKot'])->middleware('role:cashier');

        // Customer PII lookup: role-gated, minimal fields, tighter throttle.
        Route::get('/api/customers/{phone}', fn (string $phone) => Customer::where('phone', $phone)
            ->first(['id', 'name', 'loyalty_points']))
            ->middleware('role:cashier', 'throttle:60,1');

        // Kitchen.
        Route::get('/api/kds', [KdsController::class, 'index'])->middleware('role:kitchen');
        Route::post('/api/orders/{order}/ready', [KdsController::class, 'ready'])->middleware('role:kitchen');
    });
});
