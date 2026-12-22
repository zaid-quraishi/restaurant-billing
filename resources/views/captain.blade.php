<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Captain</title>
    @include('partials.pwa-meta', ['app' => 'waiter'])
    @vite(['resources/css/app.css', 'resources/js/captain/main.jsx'])
</head>
<body>
    <div id="captain"></div>
</body>
</html>
