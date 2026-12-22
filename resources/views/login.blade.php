<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ \App\Models\Setting::current()->upi_name ?? 'POS' }}</title>
    @fonts
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-full bg-warm text-ink">
    @php
        $name = \App\Models\Setting::current()->upi_name ?? 'POS';
    @endphp

    <main class="relative flex min-h-[100dvh] items-center justify-center overflow-hidden p-4">
        <div aria-hidden="true" class="pointer-events-none absolute -top-24 left-1/2 h-72 w-72 -translate-x-1/2 rounded-full bg-brand-300/30 blur-3xl"></div>

        <div class="relative w-full max-w-sm">
            {{-- Brand --}}
            <div class="mb-6 text-center">
                <div class="brand-mark mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-2xl text-2xl font-black text-white shadow-brand ring-1 ring-white/25">{{ mb_strtoupper(mb_substr($name, 0, 1)) }}</div>
                <h1 class="font-display text-2xl font-bold">{{ $name }}</h1>
            </div>

            @if(session('status'))
                <div class="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-sm font-medium text-amber-700">{{ session('status') }}</div>
            @endif

            <form method="POST" action="/login" class="space-y-3 rounded-2xl border border-line bg-surface p-5 shadow-panel">
                @csrf
                <div>
                    <label for="login" class="mb-1 block text-sm font-semibold">Email or username</label>
                    <input id="login" name="login" type="text" autocomplete="username" value="{{ old('login') }}"
                        class="w-full rounded-xl border border-line bg-cream/40 p-2.5 text-sm transition focus:border-brand-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-200">
                </div>
                <div>
                    <label for="password" class="mb-1 block text-sm font-semibold">Password</label>
                    <input id="password" name="password" type="password" autocomplete="current-password"
                        class="w-full rounded-xl border border-line bg-cream/40 p-2.5 text-sm transition focus:border-brand-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-200">
                </div>

                @error('login')
                    <div class="rounded-lg bg-red-50 px-3 py-2 text-sm font-medium text-red-700">{{ $message }}</div>
                @enderror

                <div class="flex items-center justify-between">
                    <label class="flex items-center gap-2 text-sm text-stone-500">
                        <input type="checkbox" name="remember" class="rounded border-stone-300 text-brand-500 focus:ring-brand-200">
                        Remember me
                    </label>
                    {{-- Owners only: staff sign in by username and have no email, so they ask
                         the owner for a new password. --}}
                    <a href="{{ route('filament.admin.auth.password-reset.request') }}"
                        class="text-sm font-medium text-brand-600 hover:text-brand-700">Forgot password?</a>
                </div>

                <button type="submit"
                    class="h-12 w-full rounded-xl bg-brand-500 font-semibold text-white shadow-brand transition duration-200 hover:-translate-y-px hover:bg-brand-600 active:scale-[.98]">
                    Sign in
                </button>
            </form>
        </div>
    </main>
</body>
</html>
