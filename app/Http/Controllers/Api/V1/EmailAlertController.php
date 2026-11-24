<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Which voicemails the signed-in member wants emailed for one organization: none, emergencies only, or all.
 */
class EmailAlertController extends Controller
{
    public const CHOICES = ['off', 'emergency', 'all'];

    public function __invoke(Request $request, Organization $organization): JsonResponse
    {
        $validated = $request->validate(['email_voicemails' => ['required', Rule::in(self::CHOICES)]]);

        $organization->users()->updateExistingPivot($request->user()->getKey(), ['email_voicemails' => $validated['email_voicemails']]);

        return response()->json(['email_voicemails' => $validated['email_voicemails']]);
    }
}
