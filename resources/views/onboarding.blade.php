<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Get set up</title>
    @include('partials.pwa-meta', ['app' => 'owner'])
    @vite(['resources/css/app.css', 'resources/js/onboarding/main.jsx'])
</head>
<body class="bg-warm">
    <div id="onboarding"></div>
</body>
</html>
