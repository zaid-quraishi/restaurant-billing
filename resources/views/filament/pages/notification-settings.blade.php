@php
    $input = 'fi-input block w-full rounded-lg border border-gray-300 p-2.5 text-sm shadow-sm focus:border-amber-500 focus:ring-1 focus:ring-amber-500';
    $channels = $this->channels();
@endphp

<x-filament-panels::page>
    <form wire:submit="save" class="max-w-3xl space-y-8">

        <x-filament::section>
            <x-slot name="heading">Money alerts</x-slot>
            <x-slot name="description">
                These tell you when revenue is reversed or discounted. In-app alerts for these
                can't be switched off — you can only add more ways to be told.
            </x-slot>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b text-left">
                            <th class="py-2 pr-4 font-medium">Alert</th>
                            @foreach ($channels as $channel)
                                <th class="px-3 py-2 text-center font-medium">
                                    {{ $channel->label() }}
                                    @unless ($channel->isAvailable())
                                        <span class="block text-xs font-normal text-gray-400">unavailable</span>
                                    @endunless
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->criticalCategories() as $category)
                            <tr class="border-b last:border-0">
                                <td class="py-3 pr-4">
                                    <span class="font-medium">{{ $category->label() }}</span>
                                    <span class="block text-xs text-gray-500">{{ $category->description() }}</span>
                                </td>
                                @foreach ($channels as $channel)
                                    @php $key = $category->value . '|' . $channel->key(); @endphp
                                    <td class="px-3 py-3 text-center">
                                        @if ($this->isLocked($category, $channel))
                                            <span title="Money-reversal alerts can't be muted" class="text-base">🔒</span>
                                        @else
                                            <input type="checkbox" wire:model="matrix.{{ $key }}"
                                                   @disabled(! $channel->isAvailable())
                                                   class="h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500 disabled:opacity-40" />
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Day-to-day alerts</x-slot>
            <x-slot name="description">Turn any of these on or off however you like.</x-slot>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b text-left">
                            <th class="py-2 pr-4 font-medium">Alert</th>
                            @foreach ($channels as $channel)
                                <th class="px-3 py-2 text-center font-medium">{{ $channel->label() }}</th>
                            @endforeach
                            <th class="px-3 py-2 text-center font-medium">
                                Daily summary
                                <span class="block text-xs font-normal text-gray-400">instead of each one</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->normalCategories() as $category)
                            <tr class="border-b last:border-0">
                                <td class="py-3 pr-4">
                                    <span class="font-medium">{{ $category->label() }}</span>
                                    <span class="block text-xs text-gray-500">{{ $category->description() }}</span>
                                </td>
                                @foreach ($channels as $channel)
                                    @php $key = $category->value . '|' . $channel->key(); @endphp
                                    <td class="px-3 py-3 text-center">
                                        <input type="checkbox" wire:model="matrix.{{ $key }}"
                                               @disabled(! $channel->isAvailable())
                                               class="h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500 disabled:opacity-40" />
                                    </td>
                                @endforeach
                                <td class="px-3 py-3 text-center">
                                    <input type="checkbox" wire:model="digest.{{ $category->value }}"
                                           @disabled(! $this->mailAvailable())
                                           class="h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500 disabled:opacity-40" />
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @foreach ($channels as $channel)
                @unless ($channel->isAvailable())
                    <p class="mt-3 rounded-lg bg-gray-50 px-3 py-2 text-xs text-gray-600">
                        <strong>{{ $channel->label() }}:</strong> {{ $channel->unavailableReason() }}
                    </p>
                @endunless
            @endforeach
        </x-filament::section>

        @if ($this->pushAvailable())
            <x-filament::section>
                <x-slot name="heading">Phone notifications on this device</x-slot>
                <x-slot name="description">
                    Get alerts in your phone's notification shade like a normal app — even when
                    this site is closed. Turn it on per device (your phone, the counter tablet…).
                </x-slot>
                <div class="flex flex-wrap items-center gap-3"
                     x-data="pushDevice('{{ $this->vapidPublicKey() }}', '{{ csrf_token() }}')" x-init="init()">
                    <x-filament::button type="button" x-show="state === 'off'" x-on:click="enable()">
                        Enable on this device
                    </x-filament::button>
                    <x-filament::button type="button" color="gray" x-show="state === 'on'" x-on:click="disable()">
                        Turn off on this device
                    </x-filament::button>
                    <span class="text-sm text-gray-500" x-text="message"></span>
                </div>
                <script>
                    function pushDevice(vapidKey, csrf) {
                        const b64ToBytes = (b64) => {
                            const pad = '='.repeat((4 - (b64.length % 4)) % 4);
                            const raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
                            return Uint8Array.from([...raw].map((c) => c.charCodeAt(0)));
                        };
                        return {
                            state: 'unsupported',
                            message: '',
                            async init() {
                                if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
                                    this.message = 'This browser does not support push notifications.';
                                    return;
                                }
                                const reg = await navigator.serviceWorker.register('/sw.js');
                                const sub = await reg.pushManager.getSubscription();
                                this.state = sub ? 'on' : 'off';
                                if (sub) this.message = 'Alerts are on for this device.';
                            },
                            async enable() {
                                try {
                                    this.message = 'Asking for permission…';
                                    const reg = await navigator.serviceWorker.ready;
                                    const sub = await reg.pushManager.subscribe({
                                        userVisibleOnly: true,
                                        applicationServerKey: b64ToBytes(vapidKey),
                                    });
                                    const r = await fetch('/api/push/subscribe', {
                                        method: 'POST',
                                        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                                        body: JSON.stringify(sub.toJSON()),
                                    });
                                    if (!r.ok) throw new Error('subscribe failed');
                                    this.state = 'on';
                                    this.message = 'Done — alerts will show on this device.';
                                } catch (e) {
                                    this.message = Notification.permission === 'denied'
                                        ? 'Notifications are blocked for this site in your browser settings.'
                                        : 'Could not enable push on this device.';
                                }
                            },
                            async disable() {
                                try {
                                    const reg = await navigator.serviceWorker.ready;
                                    const sub = await reg.pushManager.getSubscription();
                                    if (sub) {
                                        await fetch('/api/push/subscribe', {
                                            method: 'DELETE',
                                            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                                            body: JSON.stringify({ endpoint: sub.endpoint }),
                                        });
                                        await sub.unsubscribe();
                                    }
                                    this.state = 'off';
                                    this.message = 'Push is off for this device.';
                                } catch (e) {
                                    this.message = 'Could not turn push off cleanly — it will expire on its own.';
                                }
                            },
                        };
                    }
                </script>
            </x-filament::section>
        @endif

        <x-filament::section>
            <x-slot name="heading">When to alert</x-slot>
            <div class="grid gap-4 sm:grid-cols-3">
                <div>
                    <label class="mb-1 block text-sm font-medium">Email or push discounts above (₹)</label>
                    <input type="number" step="0.01" min="0" wire:model="discountThreshold" class="{{ $input }}" />
                    <p class="mt-1 text-xs text-gray-500">Every discount is recorded in-app. 0 sends all of them.</p>
                    @error('discountThreshold') <p class="mt-1 text-xs text-danger-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">Quiet hours from</label>
                    <input type="time" wire:model="quietStart" class="{{ $input }}" />
                    @error('quietStart') <p class="mt-1 text-xs text-danger-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">Quiet hours until</label>
                    <input type="time" wire:model="quietEnd" class="{{ $input }}" />
                    @error('quietEnd') <p class="mt-1 text-xs text-danger-600">{{ $message }}</p> @enderror
                </div>
            </div>
            <p class="mt-3 text-xs text-gray-500">
                During quiet hours day-to-day alerts stay in the app only — nothing is emailed or pushed.
                Money alerts always come through.
            </p>
        </x-filament::section>

        <x-filament::button type="submit">Save</x-filament::button>
    </form>
</x-filament-panels::page>
