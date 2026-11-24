<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\RecurringGift;
use App\Payments\PaymentManager;
use App\Services\Donations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * The donor's own page for a monthly gift, reached by the private link in their emails: see it, put a new
 * card on it, or cancel it. No account or password.
 */
class MonthlyGiftController extends Controller
{
    public function show(Organization $organization, string $token): Response
    {
        $gift = $this->gift($organization, $token);
        $gateway = PaymentManager::for($organization);

        $response = response()->view('give-monthly', [
            'organization' => $organization,
            'gift' => $gift,
            'config' => $gateway && $gift->status !== 'cancelled' ? [
                'processor' => $gateway->browserConfig()['processor'],
                'publicKey' => $gateway->browserConfig()['public_key'],
                'scriptUrl' => $gateway->browserConfig()['script_url'],
                'cardAction' => route('give.monthly.card', ['organization' => $organization->slug, 'token' => $token]),
                'cancelAction' => route('give.monthly.cancel', ['organization' => $organization->slug, 'token' => $token]),
                'name' => $gift->donor_name,
                'email' => $gift->donor_email,
            ] : null,
        ]);

        $response = $gateway ? GiveController::withSecurityHeaders($response, $gateway->browserConfig()) : $response;

        // The page's address is the donor's private link; don't pass it on to other sites.
        return $response->header('Referrer-Policy', 'no-referrer');
    }

    public function updateCard(Request $request, Organization $organization, string $token, Donations $donations): JsonResponse
    {
        $gift = $this->gift($organization, $token);
        abort_if($gift->status === 'cancelled', 410);

        $validated = $request->validate(['token' => ['required', 'string', 'max:255']]);

        try {
            $result = $donations->replaceMonthlyCard($gift, $validated['token']);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        if (! $result->succeeded()) {
            return response()->json(['message' => $result->donorMessage ?? 'That card could not be saved.'], 402);
        }

        return response()->json(['message' => "Thank you! Your monthly gift will use {$gift->fresh('savedCard')->savedCard->label()} from now on."]);
    }

    public function cancel(Organization $organization, string $token): JsonResponse
    {
        $gift = $this->gift($organization, $token);

        if ($gift->status !== 'cancelled') {
            $gift->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        }

        return response()->json(['message' => "Your monthly gift to {$organization->name} is cancelled. Thank you for your support."]);
    }

    private function gift(Organization $organization, string $token): RecurringGift
    {
        return $organization->recurringGifts()->where('manage_token', $token)->with('savedCard')->firstOrFail();
    }
}
