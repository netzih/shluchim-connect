<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Organization;
use App\Payments\PaymentManager;
use App\Services\Donations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Vite;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * The public donate page for one organization. Card numbers are typed into the processor's own fields
 * (PayArc Hosted Fields or Stripe Elements); this controller only ever sees the single-use token.
 */
class GiveController extends Controller
{
    public function show(Request $request, Organization $organization): Response
    {
        $gateway = PaymentManager::for($organization);
        abort_unless($gateway && $organization->donations_enabled, 404);

        $conversation = Conversation::forGiveToken($organization, $request->query('d'));
        $amount = (float) $request->query('amount', 0);

        $response = response()->view('give', [
            'organization' => $organization,
            'config' => [
                'processor' => $gateway->browserConfig()['processor'],
                'publicKey' => $gateway->browserConfig()['public_key'],
                'scriptUrl' => $gateway->browserConfig()['script_url'],
                'action' => route('give.store', ['organization' => $organization->slug]),
                'giveToken' => $conversation ? $request->query('d') : null,
                'organizationName' => $organization->name,
            ],
            'amounts' => $organization->suggestedAmounts(),
            'presetAmount' => $amount >= 1 && $amount <= Donations::MAX_CENTS / 100 ? $amount : null,
            'savePhoneEnding' => $conversation && $organization->sms_active ? substr((string) $conversation->phone, -4) : null,
        ]);

        return self::withSecurityHeaders($response, $gateway->browserConfig());
    }

    public function store(Request $request, Organization $organization, Donations $donations): JsonResponse
    {
        abort_unless($organization->takesDonations(), 404);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:'.(Donations::MIN_CENTS / 100), 'max:'.(Donations::MAX_CENTS / 100)],
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'dedication' => ['nullable', 'string', 'max:200'],
            'token' => ['required', 'string', 'max:255'],
            'save_card' => ['boolean'],
            'wallet' => ['boolean'],
            'frequency' => ['nullable', Rule::in(['once', 'monthly'])],
            'd' => ['nullable', 'string', 'max:16'],
            'processor' => ['required', Rule::in([$organization->payment_processor])],
        ], [
            'processor.in' => 'The donation form changed. Please reload the page and try again.',
        ]);

        $conversation = Conversation::forGiveToken($organization, $validated['d'] ?? null);
        $monthly = ($validated['frequency'] ?? 'once') === 'monthly';

        if ($monthly && ($validated['wallet'] ?? false)) {
            return response()->json(['message' => 'Apple Pay and Google Pay can be used for one-time gifts. Please use a card for a monthly gift.'], 422);
        }

        try {
            $donation = $donations->chargeToken(
                organization: $organization,
                conversation: $conversation,
                token: $validated['token'],
                amountCents: (int) round($validated['amount'] * 100),
                donor: ['name' => trim($validated['name']), 'email' => trim($validated['email']), 'phone' => $conversation?->phone],
                // Apple Pay and Google Pay tokens are single-use: they can't be saved for later gifts.
                saveCard: (bool) ($validated['save_card'] ?? false) && ! ($validated['wallet'] ?? false) && $conversation !== null,
                dedication: filled($validated['dedication'] ?? null) ? trim($validated['dedication']) : null,
                ip: $request->ip(),
                monthly: $monthly,
            );
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return match ($donation->status) {
            'succeeded' => response()->json([
                'status' => 'succeeded',
                'message' => $monthly
                    ? "Thank you! Your monthly gift of {$donation->amountForDisplay()} to {$organization->name} has started, and this month's went through. Your receipt has a link to change your card or cancel."
                    : "Thank you! Your gift of {$donation->amountForDisplay()} to {$organization->name} went through.".($organization->receipt_sender === 'app' ? ' A receipt is on its way to your email.' : ''),
            ]),
            'unknown' => response()->json(['status' => 'unknown', 'message' => $donation->donorMessage], 202),
            default => response()->json(['status' => 'declined', 'message' => $donation->donorMessage ?? 'Your card was declined.'], 402),
        };
    }

    /**
     * PCI DSS 4 asks payment pages to allow only the scripts they need. The processor's script and frames
     * are the only outside sources.
     *
     * @param  array{processor: string, public_key: string, script_url: string}  $browser
     */
    public static function withSecurityHeaders(Response $response, array $browser): Response
    {
        if (Vite::isRunningHot()) {
            return $response;
        }

        $origin = parse_url($browser['script_url'], PHP_URL_SCHEME).'://'.parse_url($browser['script_url'], PHP_URL_HOST);
        $extraSources = $browser['processor'] === 'stripe' ? ' https://*.stripe.com https://*.stripe.network https://pay.google.com' : ' https://checkout-lite.payarc.net https://pay.google.com';

        $response->headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'self'",
            "script-src 'self' {$origin}{$extraSources}",
            "style-src 'self' 'unsafe-inline' https://fonts.bunny.net",
            "font-src 'self' https://fonts.bunny.net",
            "img-src 'self' data: {$origin}{$extraSources}",
            "frame-src {$origin}{$extraSources}",
            "connect-src 'self' {$origin}{$extraSources}",
            "form-action 'self'",
            "frame-ancestors 'none'",
            "base-uri 'self'",
        ]));
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
