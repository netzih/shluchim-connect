<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Issues the short-lived token the provider's calling SDK (Twilio Voice or Telnyx WebRTC) needs to place calls from the app.
 */
class VoiceTokenController extends Controller
{
    public function __invoke(Request $request, Organization $organization): JsonResponse
    {
        if (! $organization->hasTelephony() || ! $organization->phone_number) {
            return response()->json(['message' => 'This organization has no phone number set up yet.'], 409);
        }

        $provider = $organization->telephony();

        try {
            $token = $provider->browserCallingToken($request->user());
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => "In-app calling could not be set up with {$provider->name()}. Try \"Ring my phone\" instead."], 502);
        }

        return response()->json([...$token, 'number' => $organization->phone_number]);
    }
}
