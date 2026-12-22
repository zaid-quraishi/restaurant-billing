<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @php($upi = \App\Models\Setting::current())
    @php($restaurantName = $upi->upi_name ?: 'Our Kitchen')
    @php($restaurantLogo = $upi->logoUrl() ?? '')
    <meta name="upi-id" content="{{ $upi->upi_id }}">
    <meta name="upi-name" content="{{ $upi->upi_name }}">
    <meta name="restaurant-name" content="{{ $restaurantName }}">
    <meta name="restaurant-logo" content="{{ $restaurantLogo }}">
    <title>Till · {{ $restaurantName }}</title>
    @include('partials.pwa-meta', ['app' => 'cashier'])
    @vite(['resources/css/app.css', 'resources/js/pos/main.jsx'])
</head>
<body>
    <div id="pos"></div>
</body>
</html>
