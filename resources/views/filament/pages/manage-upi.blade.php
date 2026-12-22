@php
    $input = 'fi-input block w-full rounded-lg border border-gray-300 p-2.5 text-sm shadow-sm focus:border-amber-500 focus:ring-1 focus:ring-amber-500';
@endphp

<x-filament-panels::page>
    <form wire:submit="save" class="max-w-2xl space-y-8">

        <x-filament::section>
            <x-slot name="heading">Payments (UPI)</x-slot>
            <x-slot name="description">The bill QR and online orders pay this UPI ID directly.</x-slot>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-sm font-medium">UPI ID</label>
                    <input type="text" wire:model="f.upi_id" placeholder="yourname@okhdfcbank" class="{{ $input }}" />
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">Payee name</label>
                    <input type="text" wire:model="f.upi_name" placeholder="My Shop" class="{{ $input }}" />
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">GSTIN</label>
                    <input type="text" wire:model="f.gstin" maxlength="15" placeholder="22AAAAA0000A1Z5" class="{{ $input }}" />
                    <p class="mt-1 text-xs text-gray-500">Leave blank if unregistered/composition — bills print as "Bill of Supply".</p>
                </div>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Brand &amp; ordering</x-slot>
            <div class="space-y-4">
                <div>
                    <label class="mb-1 block text-sm font-medium">Logo (optional) — we'll pick your accent colour from it.</label>
                    <div class="flex items-center gap-4">
                        @if ($currentLogo)
                            <img src="{{ $currentLogo }}" alt="Current logo" class="h-14 w-14 shrink-0 rounded-lg border border-gray-200 object-contain p-1" />
                        @endif
                        @if ($accentColor)
                            <span class="flex items-center gap-2 text-xs text-gray-500">
                                <span class="inline-block h-6 w-6 rounded-full border border-gray-200" style="background: {{ $accentColor }}"></span>
                                {{ $accentColor }}
                            </span>
                        @endif
                    </div>
                    <input type="file" wire:model="logo" accept="image/*" class="mt-2 block w-full text-sm text-gray-600 file:mr-3 file:rounded-lg file:border-0 file:bg-amber-500 file:px-3 file:py-2 file:text-sm file:font-semibold file:text-white hover:file:bg-amber-600" />
                    <div wire:loading wire:target="logo" class="mt-1 text-xs text-gray-400">Uploading…</div>
                    @error('logo') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-gray-500">PNG or JPG — any size, we'll optimize it. Leave blank to keep the saffron theme.</p>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">Tagline</label>
                    <input type="text" wire:model="f.tagline" placeholder="Fresh, hot and made to order" class="{{ $input }}" />
                </div>
                <label class="flex items-center gap-3 text-sm">
                    <input type="checkbox" wire:model="online_ordering" class="rounded border-gray-300 text-amber-500 focus:ring-amber-400" />
                    <span><b>Online ordering open</b> — customers can place orders on the website.</span>
                </label>
                <label class="flex items-center gap-3 text-sm">
                    <input type="checkbox" wire:model="delivery_enabled" class="rounded border-gray-300 text-amber-500 focus:ring-amber-400" />
                    <span><b>Delivery enabled</b> — offer delivery as well as pickup.</span>
                </label>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">About page</x-slot>
            <div class="space-y-4">
                <div>
                    <label class="mb-1 block text-sm font-medium">Brand story</label>
                    <textarea wire:model="f.about_story" rows="4" class="{{ $input }}"></textarea>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">Founder message</label>
                    <textarea wire:model="f.founder_message" rows="2" class="{{ $input }}"></textarea>
                </div>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Contact &amp; footer</x-slot>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-sm font-medium">Phone</label>
                    <input type="text" wire:model="f.phone" class="{{ $input }}" />
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">WhatsApp number</label>
                    <input type="text" wire:model="f.whatsapp" placeholder="+91 98xxxxxxx" class="{{ $input }}" />
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">Instagram URL</label>
                    <input type="url" wire:model="f.instagram" class="{{ $input }}" />
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">Facebook URL</label>
                    <input type="url" wire:model="f.facebook" class="{{ $input }}" />
                </div>
                <div class="sm:col-span-2">
                    <label class="mb-1 block text-sm font-medium">Opening hours</label>
                    <textarea wire:model="f.hours" rows="2" class="{{ $input }}" placeholder="Mon–Sat: 9 AM – 10 PM"></textarea>
                </div>
                <div class="sm:col-span-2">
                    <label class="mb-1 block text-sm font-medium">Address</label>
                    <textarea wire:model="f.address" rows="2" class="{{ $input }}"></textarea>
                </div>
                <div class="sm:col-span-2">
                    <label class="mb-1 block text-sm font-medium">Google Maps embed URL</label>
                    <input type="url" wire:model="f.map_embed" placeholder="https://www.google.com/maps/embed?..." class="{{ $input }}" />
                    <p class="mt-1 text-xs text-gray-500">Maps → Share → Embed a map → copy the src URL.</p>
                </div>
            </div>
        </x-filament::section>

        <x-filament::button type="submit" size="lg">Save all settings</x-filament::button>
    </form>
</x-filament-panels::page>
