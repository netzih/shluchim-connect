<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\Organization;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * People who called and nobody answered, until someone calls or texts them back or clears them.
 */
class MissedCallController extends Controller
{
    public function index(Organization $organization): JsonResponse
    {
        $calls = $organization->calls()->missed()->latest()->get();
        $conversations = $organization->conversations()
            ->whereIn('phone', $calls->pluck('from')->filter()->unique())
            ->get()
            ->keyBy('phone');

        $callers = $calls->groupBy(fn (Call $call): string => $call->from ?: "unknown-{$call->id}")
            ->map(function (Collection $calls) use ($conversations): array {
                /** @var Call $latest */
                $latest = $calls->first();
                $phone = PhoneNumber::toE164($latest->from);
                $conversation = $phone ? $conversations->get($phone) : null;

                return [
                    'phone' => $phone,
                    'phone_display' => $phone ? PhoneNumber::display($phone) : 'No caller ID',
                    'name' => $conversation?->contact_name,
                    'conversation_id' => $conversation?->id,
                    'callable' => PhoneNumber::isCallable($phone),
                    'calls' => $calls->count(),
                    'call_ids' => $calls->pluck('id')->values(),
                    'what_happened' => $latest->missedOutcomeLabel(),
                    'at' => $latest->created_at->toIso8601String(),
                ];
            })
            ->values();

        return response()->json(['data' => $callers]);
    }

    /**
     * Takes the given calls, or every missed call when none are given, off the list.
     */
    public function clear(Request $request, Organization $organization): JsonResponse
    {
        $validated = $request->validate([
            'call_ids' => ['nullable', 'array', 'max:200'],
            'call_ids.*' => ['integer'],
        ]);

        $organization->calls()->missed()
            ->when($validated['call_ids'] ?? null, fn ($query, array $ids) => $query->whereKey($ids))
            ->update(['handled_at' => now()]);

        return response()->json(['ok' => true]);
    }
}
