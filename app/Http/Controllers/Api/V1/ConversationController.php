<?php

namespace App\Http\Controllers\Api\V1;

use App\Crm\ContactMatcher;
use App\Crm\CrmContact;
use App\Crm\CrmException;
use App\Crm\CrmManager;
use App\Http\Controllers\Controller;
use App\Http\Resources\CallResource;
use App\Http\Resources\ConversationNoteResource;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\DonationResource;
use App\Http\Resources\MessageResource;
use App\Http\Resources\VoicemailResource;
use App\Jobs\SyncCallToCrm;
use App\Jobs\SyncMessageToCrm;
use App\Jobs\SyncVoicemailToCrm;
use App\Models\Call;
use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Donation;
use App\Models\Message;
use App\Models\Organization;
use App\Models\Voicemail;
use App\Services\MessageSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class ConversationController extends Controller
{
    public function index(Request $request, Organization $organization): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'mine', 'needs_reply', 'archived'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $search = trim((string) ($validated['search'] ?? ''));
        $digits = preg_replace('/\D/', '', $search);

        $conversations = $organization->conversations()
            ->with(['organization', 'assignedTo'])
            ->where('status', ($validated['status'] ?? 'open') === 'archived' ? 'archived' : 'open')
            ->when(($validated['status'] ?? null) === 'needs_reply', fn ($query) => $query->whereNotNull('awaiting_reply_since'))
            ->when(($validated['status'] ?? null) === 'mine', fn ($query) => $query->where('assigned_user_id', $request->user()->id))
            ->when($search !== '', fn ($query) => $query->where(function ($query) use ($search, $digits) {
                $query->where('contact_name', 'like', "%{$search}%")
                    ->orWhere('last_preview', 'like', "%{$search}%")
                    ->when(strlen($digits) >= 3, fn ($query) => $query->orWhere('phone', 'like', "%{$digits}%"));
            }))
            ->orderByDesc('last_activity_at')
            ->paginate(30);

        return ConversationResource::collection($conversations);
    }

    public function show(Organization $organization, Conversation $conversation): JsonResponse
    {
        $messages = $conversation->messages()->with(['organization', 'sentBy'])->latest()->limit(200)->get();
        $voicemails = $conversation->voicemails()->with(['extension', 'conversation'])->latest()->limit(50)->get();

        $calls = $conversation->calls()->where('direction', 'outbound')->with('user')->latest()->limit(50)->get();
        $donations = $conversation->donations()->whereIn('status', ['succeeded', 'declined', 'unknown'])->latest()->limit(50)->get();
        $notes = $conversation->notes()->with('user')->latest()->limit(100)->get();

        $timeline = collect(MessageResource::collection($messages)->resolve())
            ->concat(VoicemailResource::collection($voicemails)->resolve())
            ->concat(CallResource::collection($calls)->resolve())
            ->concat(DonationResource::collection($donations)->resolve())
            ->concat(ConversationNoteResource::collection($notes)->resolve())
            ->sortBy('at')
            ->values();

        return response()->json([
            'conversation' => (new ConversationResource($conversation->load(['organization', 'assignedTo'])))->resolve(),
            'timeline' => $timeline,
            'person' => $this->personSummary($conversation),
        ]);
    }

    /**
     * What the side panel shows about this person: their gifts, any monthly gift, and when they first got in touch.
     *
     * @return array{first_contact_at: ?string, gifts: array{count: int, total: string, last_at: ?string}, monthly: ?array{amount: string, status: string}}
     */
    private function personSummary(Conversation $conversation): array
    {
        $gifts = $conversation->donations()->where('status', 'succeeded');
        $monthly = $conversation->recurringGifts()->whereIn('status', ['active', 'paused'])->latest()->first();

        return [
            'first_contact_at' => $conversation->created_at?->toIso8601String(),
            'gifts' => [
                'count' => (clone $gifts)->count(),
                'total' => Donation::dollars((int) (clone $gifts)->sum('amount_cents')),
                'last_at' => (clone $gifts)->latest()->first()?->created_at?->toIso8601String(),
            ],
            'monthly' => $monthly ? ['amount' => $monthly->amountForDisplay(), 'status' => $monthly->status] : null,
        ];
    }

    public function reply(Request $request, Organization $organization, Conversation $conversation, MessageSender $sender): JsonResponse
    {
        $validated = $request->validate(['body' => ['required', 'string', 'max:'.MessageSender::MAX_LENGTH]]);

        try {
            $message = $sender->send($conversation, $validated['body'], $request->user());
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => $organization->telephony()->name().' could not send this text. Try again in a moment.'], 502);
        }

        return (new MessageResource($message->load(['organization', 'sentBy'])))->response()->setStatusCode(201);
    }

    /**
     * Leaves a note for the team on this conversation. It doesn't change the inbox order or whether a reply is needed.
     */
    public function storeNote(Request $request, Organization $organization, Conversation $conversation): JsonResponse
    {
        $validated = $request->validate(['body' => ['required', 'string', 'max:2000']]);

        $note = $conversation->notes()->create([
            'organization_id' => $organization->id,
            'user_id' => $request->user()->id,
            'body' => trim($validated['body']),
        ]);

        return (new ConversationNoteResource($note->load('user')))->response()->setStatusCode(201);
    }

    /**
     * Deletes a note. Only the person who wrote it can.
     */
    public function destroyNote(Request $request, Organization $organization, Conversation $conversation, ConversationNote $note): JsonResponse
    {
        abort_unless($note->user_id === $request->user()->id, 403, 'Only the person who wrote a note can delete it.');

        $note->delete();

        return response()->json(['ok' => true]);
    }

    public function block(Organization $organization, Conversation $conversation): ConversationResource
    {
        $conversation->block();

        return new ConversationResource($conversation->load('organization'));
    }

    public function unblock(Organization $organization, Conversation $conversation): ConversationResource
    {
        $conversation->unblock();

        return new ConversationResource($conversation->load('organization'));
    }

    public function read(Organization $organization, Conversation $conversation): JsonResponse
    {
        $conversation->forceFill(['unread_count' => 0])->save();
        $conversation->voicemails()->whereNull('heard_at')->update(['heard_at' => now()]);

        return response()->json(['ok' => true]);
    }

    /**
     * Archives or reopens the conversation, and assigns it to a team member or to nobody.
     */
    public function update(Request $request, Organization $organization, Conversation $conversation): ConversationResource
    {
        $validated = $request->validate([
            'status' => ['sometimes', Rule::in(['open', 'archived'])],
            'assigned_user_id' => ['sometimes', 'nullable', 'integer', Rule::exists('organization_user', 'user_id')->where('organization_id', $organization->id)],
        ]);

        $conversation->forceFill($validated + (($validated['status'] ?? null) === 'archived' ? ['unread_count' => 0, 'awaiting_reply_since' => null] : []))->save();

        return new ConversationResource($conversation->load(['organization', 'assignedTo']));
    }

    public function rematch(Organization $organization, Conversation $conversation, ContactMatcher $matcher): JsonResponse
    {
        $crm = CrmManager::for($organization);

        if (! $crm) {
            return response()->json(['message' => 'No CRM is connected.'], 409);
        }

        try {
            $matcher->match($conversation, $crm, force: true);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'The CRM could not be reached.'], 502);
        }

        if ($conversation->crm_match_status === 'matched') {
            $this->catchUpCrm($conversation);
        }

        return (new ConversationResource($conversation->load('organization')))->response();
    }

    /**
     * Every CRM contact with this conversation's number, for choosing the right one when several share it.
     */
    public function contactCandidates(Organization $organization, Conversation $conversation): JsonResponse
    {
        $crm = CrmManager::for($organization);

        if (! $crm) {
            return response()->json(['message' => 'No CRM is connected.'], 409);
        }

        try {
            $contacts = $crm->findContactsByPhone($conversation->phone);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'The CRM could not be reached.'], 502);
        }

        return response()->json(['data' => array_map(fn (CrmContact $contact): array => [
            'id' => $contact->id,
            'name' => $contact->name,
            'url' => $crm->contactUrl($contact->id),
            'current' => $contact->id === $conversation->crm_contact_id,
        ], $contacts)]);
    }

    /**
     * Links the conversation to the contact a person picked. Only contacts with this number can be chosen.
     */
    public function chooseContact(Request $request, Organization $organization, Conversation $conversation): JsonResponse
    {
        $request->validate(['contact_id' => ['required', 'string', 'max:64']]);
        $crm = CrmManager::for($organization);

        if (! $crm) {
            return response()->json(['message' => 'No CRM is connected.'], 409);
        }

        try {
            $contact = collect($crm->findContactsByPhone($conversation->phone))->firstWhere('id', (string) $request->input('contact_id'));
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'The CRM could not be reached.'], 502);
        }

        if (! $contact) {
            throw ValidationException::withMessages(['contact_id' => 'That contact no longer has this phone number. Recheck and try again.']);
        }

        $conversation->forceFill([
            'crm_match_status' => 'matched',
            'crm_contact_id' => $contact->id,
            'contact_name' => $contact->name,
            'crm_matched_at' => now(),
        ])->save();

        $this->catchUpCrm($conversation);

        return (new ConversationResource($conversation->load('organization')))->response();
    }

    /**
     * Adds the person to the CRM when no contact has this number yet, then links the conversation to them.
     * Checks the CRM again first, so a contact added there in the meantime is linked instead of duplicated.
     */
    public function createContact(Request $request, Organization $organization, Conversation $conversation, ContactMatcher $matcher): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:64'],
            'last_name' => ['required', 'string', 'max:64'],
            'email' => ['nullable', 'email', 'max:254'],
        ]);
        $crm = CrmManager::for($organization);

        if (! $crm) {
            return response()->json(['message' => 'No CRM is connected.'], 409);
        }

        try {
            $matcher->match($conversation, $crm, force: true);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'The CRM could not be reached.'], 502);
        }

        if ($conversation->crm_match_status === 'ambiguous') {
            return response()->json(['message' => 'Several CRM contacts already have this number. Choose one of them instead.'], 409);
        }

        $created = $conversation->crm_match_status !== 'matched';

        if ($created) {
            try {
                $contact = $crm->createContact($conversation->phone, trim($validated['first_name']), trim($validated['last_name']), $validated['email'] ?? null);
            } catch (CrmException $exception) {
                report($exception);

                return response()->json(['message' => $exception->getMessage()], 502);
            } catch (Throwable $exception) {
                report($exception);

                return response()->json(['message' => 'The CRM could not be reached.'], 502);
            }

            $conversation->forceFill([
                'crm_match_status' => 'matched',
                'crm_contact_id' => $contact->id,
                'contact_name' => $contact->name,
                'crm_matched_at' => now(),
            ])->save();
        }

        $this->catchUpCrm($conversation);

        return (new ConversationResource($conversation->load('organization')))->response()->setStatusCode($created ? 201 : 200);
    }

    /**
     * Logs anything that came in before this number was matched to a contact.
     */
    private function catchUpCrm(Conversation $conversation): void
    {
        $conversation->messages()->whereNull('crm_activity_id')->oldest()->each(fn (Message $message) => SyncMessageToCrm::dispatch($message));
        $conversation->voicemails()->whereNull('crm_activity_id')->each(fn (Voicemail $voicemail) => SyncVoicemailToCrm::dispatch($voicemail));
        $conversation->calls()->where('direction', 'outbound')->whereNull('crm_activity_id')->each(fn (Call $call) => SyncCallToCrm::dispatch($call));
    }
}
