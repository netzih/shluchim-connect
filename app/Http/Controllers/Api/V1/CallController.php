<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CallResource;
use App\Models\Conversation;
use App\Models\Organization;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Places a call as the organization: rings the staff member's phone, then connects them to the number they entered.
 */
class CallController extends Controller
{
    public function store(Request $request, Organization $organization): JsonResponse
    {
        $user = $request->user();
        $request->validate(['to' => ['required', 'string', 'max:30']]);
        $to = PhoneNumber::toE164($request->input('to'));

        if (! PhoneNumber::isCallable($to)) {
            throw ValidationException::withMessages(['to' => 'Enter a 10-digit US or Canadian phone number.']);
        }

        if (! $user->phone) {
            throw ValidationException::withMessages(['phone' => 'Add the phone number to ring you on first.']);
        }

        if ($to === $organization->phone_number || $to === $user->phone) {
            throw ValidationException::withMessages(['to' => "That's your own number."]);
        }

        if (! $organization->hasTelephony() || ! $organization->phone_number) {
            return response()->json(['message' => 'This organization has no phone number set up yet.'], 409);
        }

        $conversation = Conversation::forPhone($organization, $to);

        $call = $organization->calls()->create([
            'call_sid' => 'pending-'.Str::uuid(),
            'direction' => 'outbound',
            'from' => $organization->phone_number,
            'to' => $to,
            'user_id' => $user->id,
            'conversation_id' => $conversation->id,
            'outcome' => 'ringing-staff',
        ]);

        try {
            $call->update(['call_sid' => $organization->telephony()->ringStaffForOutboundCall($user->phone, $call->id)]);
        } catch (Throwable $exception) {
            report($exception);
            $call->delete();

            return response()->json(['message' => $organization->telephony()->name().' could not place the call. Try again in a moment.'], 502);
        }

        $conversation->recordOutbound('📞 Outgoing call', byStaff: true);

        return response()->json([
            'call' => (new CallResource($call->load('user')))->resolve(),
            'conversation_id' => $conversation->id,
            'ringing' => PhoneNumber::display($user->phone),
        ], 201);
    }
}
