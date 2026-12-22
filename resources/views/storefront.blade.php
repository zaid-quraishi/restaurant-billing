<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @php($s = \App\Models\Setting::current())
    <title>{{ $s->upi_name ?? 'Our Kitchen' }} — order online</title>
    <meta name="description" content="{{ $s->tagline ?? 'Order fresh, hot and delicious — pickup or delivery.' }}">
    @include('partials.pwa-meta', ['app' => 'storefront'])
    @vite(['resources/css/app.css', 'resources/js/shop/main.jsx'])
    {{-- Paint the owner's chosen accent on first byte — placed after app.css's
         link so it wins the cascade on the equal-specificity `:root` rule (last
         wins), and BEFORE main.jsx runs, so there's no flash of the saffron
         default while /shop/api/content is still in flight. No accent set →
         empty string → app.css's own saffron @theme values stand untouched. --}}
    {!! \App\Support\AccentTheme::styleTag($s->accent_color) !!}
</head>
<body class="min-h-full bg-cream text-ink">
    <div id="shop"></div>
</body>
</html>
