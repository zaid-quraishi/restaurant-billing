<x-mail::message>
# What happened at {{ $restaurant }}

Here's a summary of the last day. Anything urgent was sent to you as it happened.

@foreach ($notifications as $note)
**{{ $note->data['title'] ?? 'Update' }}**
{{ $note->data['body'] ?? '' }}
_{{ $note->created_at?->format('D j M, g:ia') }}_

@endforeach

<x-mail::button :url="$url ?? config('app.url')">
Open your dashboard
</x-mail::button>

You're getting one summary instead of separate emails because you chose digest
mode for these alerts. Change that any time under Notifications in your admin panel.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
