<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @php($settings = \App\Models\Setting::current())
    @php($restaurantName = $settings->upi_name ?: 'Our Kitchen')
    <meta name="restaurant-name" content="{{ $restaurantName }}">
    <meta name="restaurant-logo" content="{{ $settings->logoUrl() ?? '' }}">
    <title>Import Menu · {{ $restaurantName }}</title>
    @fonts
    @vite(['resources/css/app.css', 'resources/js/menu-import/main.jsx'])
</head>
<body class="bg-cream">
    <div id="menu-import"></div>
</body>
</html>
