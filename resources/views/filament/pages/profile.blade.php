@php
    $input = 'fi-input block w-full rounded-lg border border-gray-300 p-2.5 text-sm shadow-sm focus:border-amber-500 focus:ring-1 focus:ring-amber-500';
@endphp

<x-filament-panels::page>
    <div class="max-w-2xl space-y-8">

        <x-filament::section>
            <x-slot name="heading">Your details</x-slot>
            <form wire:submit="updateDetails" class="space-y-4">
                <div>
                    <label class="mb-1 block text-sm font-medium">Name</label>
                    <input type="text" wire:model="name" class="{{ $input }}" />
                    @error('name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">Email</label>
                    <input type="email" wire:model="email" class="{{ $input }}" />
                    @error('email') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <x-filament::button type="submit">Save details</x-filament::button>
            </form>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Change password</x-slot>
            <x-slot name="description">Changing it signs out every other device.</x-slot>
            <form wire:submit="updatePassword" class="space-y-4">
                <div>
                    <label class="mb-1 block text-sm font-medium">Current password</label>
                    <input type="password" wire:model="current_password" autocomplete="current-password" class="{{ $input }}" />
                    @error('current_password') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="mb-1 block text-sm font-medium">New password</label>
                        <input type="password" wire:model="password" autocomplete="new-password" class="{{ $input }}" />
                        @error('password') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="mb-1 block text-sm font-medium">Confirm new password</label>
                        <input type="password" wire:model="password_confirmation" autocomplete="new-password" class="{{ $input }}" />
                    </div>
                </div>
                <x-filament::button type="submit" color="gray">Change password</x-filament::button>
            </form>
        </x-filament::section>

    </div>
</x-filament-panels::page>
