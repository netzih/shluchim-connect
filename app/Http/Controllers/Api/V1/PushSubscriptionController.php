<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PushSubscription;
use App\Services\WebPushGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Lets a signed-in device turn alerts on or off and choose which kinds it gets.
 */
class PushSubscriptionController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $request->validate(['endpoint' => ['required', 'string']]);

        $subscription = $request->user()->pushSubscriptions()->where('endpoint', $request->query('endpoint'))->first();

        return response()->json(['subscription' => $subscription ? $this->present($subscription) : null]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'url:https', 'max:1000'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'content_encoding' => ['nullable', 'in:aesgcm,aes128gcm'],
            'texts' => ['sometimes', 'boolean'],
            'voicemails' => ['sometimes', 'boolean'],
        ]);

        // A device belongs to whoever is signed in on it now.
        $subscription = PushSubscription::updateOrCreate(['endpoint' => $data['endpoint']], array_filter([
            'user_id' => $request->user()->id,
            'public_key' => $data['keys']['p256dh'],
            'auth_token' => $data['keys']['auth'],
            'content_encoding' => $data['content_encoding'] ?? 'aes128gcm',
            'notify_texts' => $data['texts'] ?? null,
            'notify_voicemails' => $data['voicemails'] ?? null,
            'device' => Str::limit((string) $request->userAgent(), 250, ''),
        ], fn ($value) => $value !== null));

        return response()->json(['subscription' => $this->present($subscription)]);
    }

    public function destroy(Request $request): Response
    {
        $request->validate(['endpoint' => ['required', 'string']]);

        $request->user()->pushSubscriptions()->where('endpoint', $request->input('endpoint'))->delete();

        return response()->noContent();
    }

    public function test(Request $request, WebPushGateway $gateway): JsonResponse
    {
        $request->validate(['endpoint' => ['required', 'string']]);

        $subscription = $request->user()->pushSubscriptions()->where('endpoint', $request->input('endpoint'))->firstOrFail();

        if (! $gateway->isConfigured()) {
            return response()->json(['message' => 'Alerts are not set up on the server yet.'], 503);
        }

        $expired = $gateway->send([$subscription], [
            'title' => 'Alerts are on',
            'body' => 'You will get alerts like this for new texts and voicemails.',
            'url' => '/app/alerts',
            'tag' => 'test',
        ]);

        if ($expired !== []) {
            $subscription->delete();

            return response()->json(['message' => 'This device is no longer subscribed. Turn alerts on again.'], 410);
        }

        return response()->json(['sent' => true]);
    }

    /**
     * @return array{texts: bool, voicemails: bool}
     */
    private function present(PushSubscription $subscription): array
    {
        return ['texts' => $subscription->notify_texts, 'voicemails' => $subscription->notify_voicemails];
    }
}
