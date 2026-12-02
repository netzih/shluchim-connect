<?php

namespace App\Models;

use App\Payments\PaymentManager;
use App\Telephony\TelephonyManager;
use App\Telephony\TelephonyProvider;
use App\Telephony\TelnyxProvider;
use App\Telephony\TwilioProvider;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Organization extends Model
{
    use HasFactory;

    public const DEFAULT_OFFICE_HOURS = [
        // ISO weekday (1 = Monday ... 7 = Sunday) => [open, close] or null for closed.
        '1' => ['09:00', '19:00'],
        '2' => ['09:00', '19:00'],
        '3' => ['09:00', '19:00'],
        '4' => ['09:00', '19:00'],
        '5' => ['09:00', '19:00'],
        '6' => ['09:00', '19:00'], // Shabbos itself is handled by shabbos_mode; this covers Motzei Shabbos.
        '7' => ['09:00', '19:00'],
    ];

    protected $fillable = [
        'name', 'slug', 'timezone', 'location_name', 'latitude', 'longitude', 'in_israel',
        'candle_lighting_minutes', 'havdalah_minutes', 'shabbos_mode',
        'telephony_provider', 'twilio_account_sid', 'twilio_auth_token', 'phone_number', 'twilio_number_sid', 'voice_active',
        'telnyx_api_key', 'telnyx_public_key', 'telnyx_number_id',
        'sms_active', 'sms_outbound_enabled', 'missed_call_text_enabled', 'missed_call_text', 'crm_driver', 'crm_url', 'crm_client_id', 'crm_api_key', 'crm_source_contact_id',
        'crm_do_not_text_field',
        'office_hours', 'caller_id_mode', 'voicemail_digit', 'ring_timeout', 'voicemail_max_seconds', 'transcribe_voicemails', 'tts_voice',
        'greeting', 'after_hours_message', 'shabbos_message', 'voicemail_prompt', 'whisper_message',
        'menu_reads_options', 'greeting_audio', 'after_hours_audio', 'shabbos_audio', 'voicemail_audio',
        'emergency_enabled', 'emergency_digit', 'emergency_phone', 'emergency_prompt',
        'donations_enabled', 'payment_processor', 'payarc_bearer_token', 'payarc_client_id', 'payarc_sandbox',
        'stripe_secret_key', 'stripe_publishable_key', 'donation_amounts', 'donate_digit', 'phone_pay_connector',
        'receipt_sender', 'legal_name', 'ein',
    ];

    /**
     * Messages a caller can hear, each with a text fallback and an optional recording.
     *
     * @var array<string, string>
     */
    public const RECORDABLE = [
        'greeting' => 'Greeting',
        'after_hours' => 'After-hours message',
        'shabbos' => 'Shabbos message',
        'voicemail' => 'Voicemail prompt',
    ];

    /**
     * Each CRM's connection settings. Only the selected CRM's are in these columns; the others wait in crm_saved.
     *
     * @var list<string>
     */
    public const CRM_FIELDS = ['crm_url', 'crm_client_id', 'crm_api_key', 'crm_source_contact_id', 'crm_do_not_text_field'];

    /**
     * Provider-side objects the app creates in a Telnyx account. They belong to one account, so they're
     * forgotten when the API key changes and created again on next use.
     *
     * @var list<string>
     */
    public const TELNYX_RESOURCES = ['telnyx_texml_app_id', 'telnyx_outbound_profile_id', 'telnyx_messaging_profile_id', 'telnyx_credential_connection_id'];

    protected $hidden = ['twilio_auth_token', 'twilio_api_key_secret', 'telnyx_api_key', 'crm_api_key', 'crm_saved', 'payarc_bearer_token', 'stripe_secret_key'];

    /**
     * Mirrors the column defaults so new, unsaved-then-created models behave the same as loaded ones.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'timezone' => 'America/Los_Angeles',
        'telephony_provider' => 'twilio',
        'in_israel' => false,
        'candle_lighting_minutes' => 18,
        'shabbos_mode' => true,
        'voice_active' => false,
        'sms_active' => false,
        'sms_outbound_enabled' => false,
        'missed_call_text_enabled' => false,
        'caller_id_mode' => 'caller',
        'voicemail_digit' => 0,
        'menu_reads_options' => true,
        'ring_timeout' => 20,
        'voicemail_max_seconds' => 180,
        'transcribe_voicemails' => false,
        'emergency_enabled' => false,
        'emergency_digit' => 9,
        'donations_enabled' => false,
        'payarc_sandbox' => false,
        'receipt_sender' => 'app',
    ];

    protected function casts(): array
    {
        return [
            'twilio_auth_token' => 'encrypted',
            'twilio_api_key_secret' => 'encrypted',
            'telnyx_api_key' => 'encrypted',
            'crm_api_key' => 'encrypted',
            'crm_saved' => 'encrypted:array',
            'sms_active' => 'boolean',
            'sms_outbound_enabled' => 'boolean',
            'missed_call_text_enabled' => 'boolean',
            'office_hours' => 'array',
            'in_israel' => 'boolean',
            'shabbos_mode' => 'boolean',
            'voice_active' => 'boolean',
            'latitude' => 'float',
            'longitude' => 'float',
            'voicemail_digit' => 'integer',
            'menu_reads_options' => 'boolean',
            'transcribe_voicemails' => 'boolean',
            'emergency_enabled' => 'boolean',
            'emergency_digit' => 'integer',
            'donations_enabled' => 'boolean',
            'payarc_bearer_token' => 'encrypted',
            'payarc_sandbox' => 'boolean',
            'stripe_secret_key' => 'encrypted',
            'donation_amounts' => 'array',
            'donate_digit' => 'integer',
            'announcements_enabled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Organization $org) {
            $org->uuid ??= (string) Str::uuid();
            $org->slug ??= Str::slug($org->name);
            $org->office_hours ??= self::DEFAULT_OFFICE_HOURS;
        });

        // In-app calling credentials belong to one Twilio account; set them up again after switching accounts.
        static::saving(function (Organization $org) {
            if ($org->exists && $org->isDirty('twilio_account_sid')) {
                $org->forceFill(['twilio_api_key_sid' => null, 'twilio_api_key_secret' => null, 'twilio_twiml_app_sid' => null]);
            }

            if ($org->exists && $org->isDirty('telnyx_api_key')) {
                $org->forceFill(array_fill_keys(self::TELNYX_RESOURCES, null));
                $org->users()->newPivotStatement()->where('organization_id', $org->id)
                    ->update(['telnyx_credential_id' => null, 'telnyx_sip_username' => null]);
            }

            if ($org->exists && $org->isDirty('crm_driver')) {
                $org->swapCrmSettings();
            }
        });

        // Contact IDs from the old CRM mean nothing in the new one, so match every number again.
        static::updated(function (Organization $org) {
            if ($org->wasChanged(['crm_driver', 'crm_url'])) {
                $org->conversations()->update(['crm_match_status' => null, 'crm_contact_id' => null, 'crm_matched_at' => null]);
            }
        });
    }

    /**
     * Puts the previous CRM's settings aside and brings back the newly selected CRM's, so switching
     * back and forth never needs a login typed again. Settings typed along with the switch win.
     */
    private function swapCrmSettings(): void
    {
        $saved = $this->crm_saved ?? [];
        $previous = $this->getOriginal('crm_driver');
        $selected = $this->crm_driver;

        if ($previous) {
            $saved[$previous] = array_filter(
                collect(self::CRM_FIELDS)->mapWithKeys(fn (string $field): array => [$field => $this->getOriginal($field)])->all(),
                'filled',
            );
        }

        $restored = $selected ? ($saved[$selected] ?? []) : [];

        foreach (self::CRM_FIELDS as $field) {
            if (! $selected || ! $this->isDirty($field)) {
                $this->setAttribute($field, $restored[$field] ?? null);
            }
        }

        if ($selected) {
            unset($saved[$selected]);
        }

        $this->crm_saved = array_filter($saved) ?: null;
    }

    /**
     * A CRM's connection settings, whether it is the selected one or set aside.
     *
     * @return array<string, mixed>
     */
    public function crmSettingsFor(?string $driver): array
    {
        if (! $driver) {
            return [];
        }

        if ($driver === $this->crm_driver) {
            return array_filter(collect(self::CRM_FIELDS)->mapWithKeys(fn (string $field): array => [$field => $this->getAttribute($field)])->all(), 'filled');
        }

        return $this->crm_saved[$driver] ?? [];
    }

    /**
     * Deletes a CRM's saved login. If it is the CRM in use, the organization is disconnected.
     */
    public function forgetCrm(string $driver): void
    {
        if ($driver === $this->crm_driver) {
            $this->update(['crm_driver' => null]);
        }

        $saved = $this->crm_saved ?? [];
        unset($saved[$driver]);
        $this->forceFill(['crm_saved' => $saved ?: null])->save();
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('role', 'email_voicemails', 'telnyx_credential_id', 'telnyx_sip_username')->withTimestamps();
    }

    public function extensions(): HasMany
    {
        return $this->hasMany(Extension::class)->orderBy('digit');
    }

    public function calls(): HasMany
    {
        return $this->hasMany(Call::class);
    }

    public function specialDays(): HasMany
    {
        return $this->hasMany(SpecialDay::class);
    }

    public function announcements(): HasMany
    {
        return $this->hasMany(Announcement::class);
    }

    /**
     * People who texted JOIN and haven't opted out or been blocked since.
     */
    public function announcementSubscribers(): HasMany
    {
        return $this->conversations()->whereNotNull('subscribed_at')->whereNull('opted_out_at')->whereNull('blocked_at');
    }

    /**
     * Announcements go out only after an admin confirmed an approved campaign covers them, and texting is on.
     */
    public function sendsAnnouncements(): bool
    {
        return $this->announcements_enabled_at !== null && $this->sms_active && $this->sms_outbound_enabled;
    }

    public function savedReplies(): HasMany
    {
        return $this->hasMany(SavedReply::class)->orderBy('title');
    }

    public function donations(): HasMany
    {
        return $this->hasMany(Donation::class);
    }

    public function recurringGifts(): HasMany
    {
        return $this->hasMany(RecurringGift::class);
    }

    public function savedCards(): HasMany
    {
        return $this->hasMany(SavedCard::class);
    }

    /**
     * Suggested amounts on the donate page, in dollars.
     *
     * @return list<int>
     */
    public function suggestedAmounts(): array
    {
        return array_values(array_filter(array_map('intval', $this->donation_amounts ?: [18, 36, 72, 180, 360]), fn (int $amount): bool => $amount > 0));
    }

    /**
     * Donations are offered once they are turned on and a processor is connected.
     */
    public function takesDonations(): bool
    {
        return $this->donations_enabled && PaymentManager::for($this) !== null;
    }

    /**
     * The phone menu offers donations only when a caller can do something there: get a link by text, or key in a card.
     */
    public function offersDonationsByPhone(): bool
    {
        return $this->donate_digit !== null && $this->takesDonations()
            && (($this->sms_active && $this->sms_outbound_enabled) || $this->takesCardsByPhone());
    }

    /**
     * Callers can key in a card only through a Twilio Pay Connector; Telnyx's connector would send raw card numbers to this app.
     */
    public function takesCardsByPhone(): bool
    {
        return $this->takesDonations() && filled($this->phone_pay_connector) && $this->telephony_provider === TwilioProvider::KEY;
    }

    public function voicemails(): HasMany
    {
        return $this->hasMany(Voicemail::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * Public URL of a recorded message, or null if the organization uses text-to-speech for it.
     */
    public function audioUrl(string $slot): ?string
    {
        $path = $this->{"{$slot}_audio"} ?? null;

        return $path ? Storage::disk('public')->url($path) : null;
    }

    /**
     * Whether the organization has entered working-looking credentials for its phone provider.
     */
    public function hasTelephony(): bool
    {
        return $this->telephony_provider === TelnyxProvider::KEY
            ? filled($this->telnyx_api_key) && filled($this->telnyx_public_key)
            : filled($this->twilio_account_sid) && filled($this->twilio_auth_token);
    }

    public function telephony(): TelephonyProvider
    {
        return TelephonyManager::for($this);
    }

    /**
     * The provider's id for the organization's phone number.
     */
    public function phoneNumberId(): ?string
    {
        return $this->telephony_provider === TelnyxProvider::KEY ? $this->telnyx_number_id : $this->twilio_number_sid;
    }

    /**
     * A webhook URL for this organization under its own provider, e.g. /twilio/{uuid}/voice/incoming.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function webhookUrl(string $name, array $parameters = []): string
    {
        return route($name, ['provider' => $this->telephony_provider ?: TwilioProvider::KEY, 'organization' => $this, ...$parameters]);
    }

    // Spoken text, with sensible defaults when a field is left blank.

    public function greetingText(): string
    {
        return $this->greeting ?: "Thank you for calling {$this->name}.";
    }

    public function afterHoursText(): string
    {
        return $this->after_hours_message ?: "Thank you for calling {$this->name}. Our office is currently closed.";
    }

    /**
     * Whether after-hours callers are offered a key to ring the emergency number.
     */
    public function offersEmergencyLine(): bool
    {
        return $this->emergency_enabled && filled($this->emergency_phone);
    }

    public function emergencyPromptText(): string
    {
        return $this->emergency_prompt ?: "If this is an emergency, press {$this->emergency_digit}. Otherwise, stay on the line to leave a message.";
    }

    public function emergencyVoicemailText(): string
    {
        return 'Sorry, we could not reach anyone right now. Please leave your name, your phone number, and a short message, and we will call you back as soon as possible.';
    }

    public function missedCallText(): string
    {
        return $this->missed_call_text ?: "Sorry we missed your call to {$this->name}! Reply here and we'll get back to you. Msg&data rates may apply. Reply STOP to opt out.";
    }

    /**
     * Texting a caller back only works when texting is on and the provider allows sending from this number.
     */
    public function textsBackMissedCalls(): bool
    {
        return $this->missed_call_text_enabled && $this->sms_active && $this->sms_outbound_enabled;
    }

    public function shabbosText(): string
    {
        return $this->shabbos_message ?: "Thank you for calling {$this->name}. In honor of Shabbat and the holidays, we are not available. Please call back after Shabbat. Shabbat Shalom.";
    }

    public function voicemailPromptText(?Extension $extension = null): string
    {
        if ($this->voicemail_prompt) {
            return $this->voicemail_prompt;
        }

        return $extension
            ? "{$extension->name} is not available. Please leave a message after the tone."
            : 'Please leave a message after the tone.';
    }

    public function whisperText(bool $emergency = false): string
    {
        if ($emergency) {
            return "Emergency call for {$this->name}. Press 1 to accept.";
        }

        return $this->whisper_message ?: "Call for {$this->name}. Press 1 to accept.";
    }
}
