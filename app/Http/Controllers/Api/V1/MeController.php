<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\InboxUpdates;
use App\Services\LineSchedule;
use App\Services\WebPushGateway;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class MeController extends Controller
{
    public function show(Request $request, WebPushGateway $push, LineSchedule $schedule): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'phone_display' => PhoneNumber::display($user->phone),
            'push_public_key' => $push->isConfigured() ? $push->publicKey() : null,
            'app_version' => self::appVersion(),
            'live' => InboxUpdates::clientSettings(),
            'organizations' => $user->organizations->map(fn (Organization $organization): array => [
                'id' => $organization->id,
                'slug' => $organization->slug,
                'name' => $organization->name,
                'role' => $organization->pivot->role,
                'email_voicemails' => $organization->pivot->email_voicemails,
                'number' => PhoneNumber::display($organization->phone_number),
                'can_reply' => $organization->sms_outbound_enabled,
                'unread' => (int) $organization->conversations()->where('status', 'open')->sum('unread_count'),
                'needs_reply' => $organization->conversations()->where('status', 'open')->whereNotNull('awaiting_reply_since')->count(),
                'missed_callers' => $organization->calls()->missed()->distinct()->count('from'),
                'mine' => $organization->conversations()->where('status', 'open')->where('assigned_user_id', $user->id)->count(),
                'members' => $organization->users()->orderBy('name')->get(['users.id', 'users.name'])->map(fn ($member): array => ['id' => $member->id, 'name' => $member->name])->values(),
                'line' => [
                    'status' => $schedule->statusAt($organization)->value,
                    'until' => $schedule->closesAt($organization)?->format('g:i A'),
                    'special_day' => $schedule->specialDayAt($organization)?->name,
                ],
            ])->values(),
        ]);
    }

    /**
     * Saves the phone number that rings when this person places a call.
     */
    public function update(Request $request, WebPushGateway $push, LineSchedule $schedule): JsonResponse
    {
        $request->validate(['phone' => ['nullable', 'string', 'max:30']]);
        $phone = PhoneNumber::toE164($request->input('phone'));

        if ($request->filled('phone') && ! $phone) {
            throw ValidationException::withMessages(['phone' => 'Enter a valid phone number.']);
        }

        $request->user()->update(['phone' => $phone]);

        return $this->show($request, $push, $schedule);
    }

    /**
     * Changes with every frontend build, so open inboxes know to reload after a deploy.
     */
    public static function appVersion(): string
    {
        $manifest = public_path('build/manifest.json');

        return is_file($manifest) ? substr(md5_file($manifest), 0, 12) : 'dev';
    }
}
