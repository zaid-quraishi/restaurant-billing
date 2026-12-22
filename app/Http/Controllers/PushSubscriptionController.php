<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Owner-device push registration (routes/web.php, role:owner). The browser
// hands us its PushSubscription verbatim after the owner grants permission on
// the Notifications settings page; delivery fans out per row in
// WebPushDelivery. Idempotent per endpoint, so a re-subscribe refreshes keys
// instead of duplicating devices.
class PushSubscriptionController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail) {
                if (! PushSubscription::isAllowedEndpoint((string) $value)) {
                    $fail('This browser\'s push service is not supported.');
                }
            }],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
        ]);

        PushSubscription::register(
            $request->user(),
            $data['endpoint'],
            $data['keys']['p256dh'],
            $data['keys']['auth'],
        );

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);

        // Scoped to the caller's own rows: one owner unsubscribing can never
        // detach a co-owner's device that somehow shares an endpoint.
        PushSubscription::where('user_id', $request->user()->getKey())
            ->where('endpoint_hash', hash('sha256', $data['endpoint']))
            ->delete();

        return response()->json(['ok' => true]);
    }
}
