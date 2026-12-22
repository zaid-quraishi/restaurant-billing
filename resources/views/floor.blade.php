<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Floor</title>
    @include('partials.pwa-meta', ['app' => 'floor'])
    @vite(['resources/css/app.css', 'resources/js/floor/main.jsx'])
</head>
<body>
    <div id="floor"></div>
</body>
</html>
