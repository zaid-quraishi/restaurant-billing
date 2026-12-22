<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Kitchen Display</title>
    @include('partials.pwa-meta', ['app' => 'kitchen'])
    @vite(['resources/css/app.css', 'resources/js/kds/main.jsx'])
</head>
<body>
    <div id="kds"></div>
</body>
</html>
