<?php

namespace App\Filament\Pages\Tenancy;

use App\Crm\CrmManager;
use App\Enums\LineStatus;
use App\Filament\Actions\PreviewCallAction;
use App\Models\Organization;
use App\Services\Geocoder;
use App\Services\LineSchedule;
use App\Support\PhoneNumber;
use App\Telephony\TelephonyManager;
use App\Telephony\TelnyxProvider;
use App\Telephony\TwilioProvider;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * Settings for one organization: phone provider (Twilio or Telnyx) connection, location and Shabbos times, office hours, and what callers hear.
 */
class EditOrganization extends EditTenantProfile
{
    private const CRMS = ['civicrm' => 'CiviCRM', 'salesforce' => 'Salesforce'];

    private const DAYS = ['7' => 'Sunday', '1' => 'Monday', '2' => 'Tuesday', '3' => 'Wednesday', '4' => 'Thursday', '5' => 'Friday', '6' => 'Saturday night'];

    public static function getLabel(): string
    {
        return 'Settings';
    }

    public static function canView(Model $tenant): bool
    {
        return auth()->user()?->canManage($tenant) ?? false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('Settings')
                ->contained(false)
                ->persistTabInQueryString('section')
                ->tabs([
                    Tab::make('Phone line')
                        ->schema([
                            Section::make('Organization')
                                ->schema([
                                    TextInput::make('name')->required()->maxLength(120),
                                ]),

                            Section::make('Phone provider')
                                ->description('Your own Twilio or Telnyx account. Calls and texts are billed by the provider to that account.')
                                ->schema([
                                    Select::make('telephony_provider')
                                        ->label('Provider')
                                        ->options(TelephonyManager::PROVIDERS)
                                        ->helperText(fn (Get $get): ?string => $get('telephony_provider') !== $this->tenant->telephony_provider
                                            ? 'Save to switch. Turn off the phone menu and texting inbox first.'
                                            : null)
                                        ->required()
                                        ->live(),
                                    TextInput::make('twilio_account_sid')
                                        ->label('Account SID')
                                        ->placeholder('AC…')
                                        ->helperText('Find the Account SID and Auth Token on the Twilio console home page.')
                                        ->regex('/^AC[0-9a-f]{32}$/')
                                        ->live(onBlur: true)
                                        ->visible(fn (Get $get): bool => $get('telephony_provider') === TwilioProvider::KEY),
                                    TextInput::make('twilio_auth_token')
                                        ->label('Auth Token')
                                        ->password()
                                        ->placeholder(fn (): string => $this->tenant->twilio_auth_token ? 'Saved. Leave blank to keep it.' : '')
                                        ->dehydrated(fn (?string $state): bool => filled($state))
                                        ->visible(fn (Get $get): bool => $get('telephony_provider') === TwilioProvider::KEY),
                                    Select::make('twilio_number_sid')
                                        ->label('Phone number')
                                        ->helperText('Save your SID and token first, then pick the number this menu answers.')
                                        ->options(fn (): array => $this->numberOptions(TwilioProvider::KEY))
                                        ->searchable()
                                        ->visible(fn (Get $get): bool => $get('telephony_provider') === TwilioProvider::KEY),
                                    TextInput::make('telnyx_api_key')
                                        ->label('API key')
                                        ->password()
                                        ->placeholder(fn (): string => $this->tenant->telnyx_api_key ? 'Saved. Leave blank to keep it.' : 'KEY…')
                                        ->helperText('In the Telnyx portal: Account settings → Keys & Credentials → API Keys → Create API Key.')
                                        ->dehydrated(fn (?string $state): bool => filled($state))
                                        ->visible(fn (Get $get): bool => $get('telephony_provider') === TelnyxProvider::KEY),
                                    TextInput::make('telnyx_public_key')
                                        ->label('Public key')
                                        ->helperText('On the same Keys & Credentials page, under Public Key. Used to check that calls and texts really come from Telnyx.')
                                        ->regex('/^[A-Za-z0-9+\/]{43}=$/')
                                        ->validationMessages(['regex' => 'Paste the whole public key (44 characters, ending in =).'])
                                        ->visible(fn (Get $get): bool => $get('telephony_provider') === TelnyxProvider::KEY),
                                    Select::make('telnyx_number_id')
                                        ->label('Phone number')
                                        ->helperText('Save your API key and public key first, then pick the number this menu answers.')
                                        ->options(fn (): array => $this->numberOptions(TelnyxProvider::KEY))
                                        ->searchable()
                                        ->visible(fn (Get $get): bool => $get('telephony_provider') === TelnyxProvider::KEY),
                                ])
                                ->columns(1),

                            Section::make('Forwarded calls')
                                ->schema([
                                    Radio::make('caller_id_mode')
                                        ->label('Caller ID shown on your phone')
                                        ->options([
                                            'caller' => "The caller's number",
                                            'org' => "This organization's number",
                                        ])
                                        ->helperText('Either way, you hear the announcement and press 1 to accept, so you always know it is an organization call.')
                                        ->required(),
                                    Select::make('voicemail_digit')
                                        ->label('Voicemail key')
                                        ->options(array_combine(range(0, 9), array_map('strval', range(0, 9))))
                                        ->helperText('Callers press this to leave a message. Menu keys for people are set under Phone menu.')
                                        ->required()
                                        ->notIn(fn (): array => [...$this->tenant->extensions()->pluck('digit')->all(), ...($this->tenant->donate_digit !== null ? [$this->tenant->donate_digit] : [])])
                                        ->validationMessages(['not_in' => 'That key is already used in the phone menu.']),
                                    TextInput::make('ring_timeout')
                                        ->label('Ring for (seconds) before voicemail')
                                        ->helperText('Keep this shorter than your cell carrier\'s voicemail pickup, usually about 25 seconds.')
                                        ->numeric()->minValue(10)->maxValue(60)->required(),
                                    TextInput::make('voicemail_max_seconds')
                                        ->label('Longest voicemail (seconds)')
                                        ->numeric()->minValue(30)->maxValue(600)->required(),
                                    Toggle::make('transcribe_voicemails')
                                        ->label('Transcribe voicemails')
                                        ->helperText(fn (Get $get): string => $get('telephony_provider') === TelnyxProvider::KEY
                                            ? 'Shows the words of each message in alerts, the inbox and the CRM. Telnyx bills transcription per minute on your Telnyx account.'
                                            : 'Shows the words of each message in alerts, the inbox and the CRM. Twilio bills about 5¢ a minute on your Twilio account, and only transcribes English messages under two minutes.')
                                        ->columnSpanFull(),
                                ])
                                ->columns(2),

                        ]),
                    Tab::make('What callers hear')
                        ->schema([
                            Section::make('What callers hear')
                                ->description('Type a message for the computer voice to read, or use a recording. A recording takes priority. Use "Record by phone" at the top of this page, or upload an MP3 or WAV file.')
                                ->schema([
                                    Textarea::make('greeting')
                                        ->rows(3)
                                        ->placeholder(fn (): string => $this->defaults()->greetingText()),
                                    $this->audioUpload('greeting'),
                                    Toggle::make('menu_reads_options')
                                        ->label('Read the menu options after the greeting')
                                        ->helperText('Turn this off if your greeting already says the options, like "To reach Rabbi Mendel press 1, to reach Mushky press 2, to leave a message press 0."')
                                        ->columnSpanFull(),
                                    Textarea::make('after_hours_message')->rows(2)->placeholder(fn (): string => $this->defaults()->afterHoursText()),
                                    $this->audioUpload('after_hours'),
                                    Textarea::make('shabbos_message')->rows(3)->placeholder(fn (): string => $this->defaults()->shabbosText()),
                                    $this->audioUpload('shabbos'),
                                    Textarea::make('voicemail_prompt')->rows(2)->placeholder('[Name] is not available. Please leave a message after the tone.'),
                                    $this->audioUpload('voicemail'),
                                    Textarea::make('whisper_message')->label('Announcement when you answer')->rows(2)->placeholder(fn (): string => $this->defaults()->whisperText()),
                                    TextInput::make('tts_voice')
                                        ->label('Computer voice')
                                        ->placeholder('Provider default')
                                        ->helperText('Optional voice name, for example Polly.Joanna (works with Twilio and Telnyx).'),
                                ])
                                ->columns(2),
                        ]),
                    Tab::make('Hours and Shabbos')
                        ->schema([
                            Section::make('Office hours')
                                ->description('During these hours callers get the menu. Outside them they go to voicemail, or can press the emergency key if that is on.')
                                ->schema(collect(self::DAYS)->map(fn (string $label, string $day) => Grid::make(3)->schema([
                                    Toggle::make("hours.{$day}.open")->label($label)->inline(false)->live(),
                                    TimePicker::make("hours.{$day}.from")->label('From')->seconds(false)
                                        ->visible(fn (Get $get): bool => (bool) $get("hours.{$day}.open")),
                                    TimePicker::make("hours.{$day}.to")->label('To')->seconds(false)
                                        ->visible(fn (Get $get): bool => (bool) $get("hours.{$day}.open")),
                                ]))->values()->all()),

                            Section::make('Location and Shabbos')
                                ->description('Used for office hours and for candle lighting and havdalah times.')
                                ->schema([
                                    TextInput::make('location_lookup')
                                        ->label('ZIP code or city')
                                        ->placeholder('11213 or Brooklyn, NY')
                                        ->helperText(fn (Get $get): string => filled($get('location_name')) ? "Using {$get('location_name')}." : 'Type a ZIP code or "City, State", then press the search button.')
                                        ->dehydrated(false)
                                        ->columnSpanFull()
                                        ->suffixAction(
                                            Action::make('lookUpLocation')
                                                ->icon('heroicon-o-magnifying-glass')
                                                ->label('Look up')
                                                ->action(function (?string $state, Set $set): void {
                                                    try {
                                                        $place = app(Geocoder::class)->lookup((string) $state);
                                                    } catch (Throwable $exception) {
                                                        report($exception);
                                                        Notification::make()->danger()->title('The location lookup is not responding. Try again, or enter coordinates below.')->send();

                                                        return;
                                                    }

                                                    if (! $place) {
                                                        Notification::make()->warning()->title('No place found.')->body('Try a 5-digit ZIP code, or "City, State" like "Brooklyn, NY".')->send();

                                                        return;
                                                    }

                                                    $set('latitude', $place['latitude']);
                                                    $set('longitude', $place['longitude']);
                                                    $set('timezone', $place['timezone']);
                                                    $set('in_israel', $place['in_israel']);
                                                    $set('location_name', $place['label']);
                                                    Notification::make()->success()->title("Found {$place['label']}.")->body('Press Save to keep it.')->send();
                                                }),
                                        ),
                                    Hidden::make('location_name'),
                                    Select::make('timezone')
                                        ->options(fn (): array => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                                        ->searchable()
                                        ->required(),
                                    Toggle::make('in_israel')->label('In Israel (one day of Yom Tov)'),
                                    TextInput::make('latitude')->numeric()->minValue(-90)->maxValue(90)->placeholder('37.9358')->helperText('Filled in by the lookup. Adjust only if you need to.'),
                                    TextInput::make('longitude')->numeric()->minValue(-180)->maxValue(180)->placeholder('-122.3478'),
                                    Toggle::make('shabbos_mode')
                                        ->label('Closed on Shabbos and Yom Tov')
                                        ->helperText('From candle lighting until havdalah, callers hear the Shabbos message.')
                                        ->live()
                                        ->columnSpanFull(),
                                    TextInput::make('candle_lighting_minutes')
                                        ->label('Candle lighting (minutes before sunset)')
                                        ->numeric()->minValue(0)->maxValue(60)->required()
                                        ->visible(fn (Get $get): bool => (bool) $get('shabbos_mode')),
                                    TextInput::make('havdalah_minutes')
                                        ->label('Havdalah (minutes after sunset)')
                                        ->helperText('Leave blank to use nightfall at 8.5°.')
                                        ->numeric()->minValue(0)->maxValue(120)
                                        ->visible(fn (Get $get): bool => (bool) $get('shabbos_mode')),
                                ])
                                ->columns(2),

                            Section::make('After-hours emergency line')
                                ->description('Outside office hours, callers can press a key to ring someone instead of leaving a message. Not used on Shabbos and Yom Tov.')
                                ->schema([
                                    Toggle::make('emergency_enabled')
                                        ->label('Offer an emergency key after hours')
                                        ->live()
                                        ->columnSpanFull(),
                                    Select::make('emergency_digit')
                                        ->label('Emergency key')
                                        ->options(array_combine(range(0, 9), array_map('strval', range(0, 9))))
                                        ->required()
                                        ->visible(fn (Get $get): bool => (bool) $get('emergency_enabled')),
                                    TextInput::make('emergency_phone')
                                        ->label('Ring this number')
                                        ->tel()
                                        ->placeholder('510-555-1234')
                                        ->helperText('Never shown or read to callers. If nobody presses 1 to accept, the caller goes to voicemail.')
                                        ->required(fn (Get $get): bool => (bool) $get('emergency_enabled'))
                                        ->formatStateUsing(fn (?string $state): string => PhoneNumber::display($state))
                                        ->dehydrateStateUsing(fn (?string $state): ?string => PhoneNumber::toE164($state))
                                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                            if (filled($value) && PhoneNumber::toE164((string) $value) === null) {
                                                $fail('Enter a valid phone number.');
                                            }
                                        })
                                        ->visible(fn (Get $get): bool => (bool) $get('emergency_enabled')),
                                    Textarea::make('emergency_prompt')
                                        ->label('What callers hear after the after-hours message')
                                        ->rows(2)
                                        ->placeholder(fn (Get $get): string => 'If this is an emergency, press '.($get('emergency_digit') ?? 9).'. Otherwise, stay on the line to leave a message.')
                                        ->columnSpanFull()
                                        ->visible(fn (Get $get): bool => (bool) $get('emergency_enabled')),
                                ])
                                ->columns(2),

                        ]),
                    Tab::make('Texting')
                        ->schema([
                            Section::make('Texting')
                                ->schema([
                                    Toggle::make('sms_outbound_enabled')
                                        ->label('Allow replies from this number')
                                        ->helperText(fn (): string => 'Keep this off until '.$this->tenant->telephony()->name().' approves texting registration (A2P 10DLC) for this number. Incoming texts reach the inbox either way.')
                                        ->live(),
                                    Toggle::make('missed_call_text_enabled')
                                        ->label('Text callers back when nobody answers')
                                        ->helperText('Once a day at most per caller, US and Canadian cell numbers only. On Shabbos and Yom Tov the text waits until after havdalah.')
                                        ->disabled(fn (Get $get): bool => ! $get('sms_outbound_enabled'))
                                        ->live(),
                                    Textarea::make('missed_call_text')
                                        ->label('Text they receive')
                                        ->placeholder(fn (): string => (clone $this->tenant)->forceFill(['missed_call_text' => null])->missedCallText())
                                        ->helperText('Leave blank to use the message shown. Keep "Reply STOP to opt out" so carriers don\'t block it.')
                                        ->rows(2)
                                        ->maxLength(320)
                                        ->visible(fn (Get $get): bool => (bool) $get('missed_call_text_enabled')),
                                ]),

                        ]),
                    Tab::make('CRM')
                        ->schema([
                            Section::make('CRM')
                                ->description('Texts, voicemails and calls are logged as activities on the matching contact.')
                                ->schema([
                                    Select::make('crm_driver')
                                        ->label('CRM')
                                        ->options(self::CRMS)
                                        ->placeholder('None')
                                        ->helperText(function (): ?string {
                                            $kept = collect(self::CRMS)->filter(fn (string $label, string $driver): bool => $driver !== $this->tenant->crm_driver && $this->tenant->crmSettingsFor($driver) !== [])->values();

                                            return $kept->isEmpty() ? null : 'Your '.$kept->join(' and ').' login is saved for when you switch back.';
                                        })
                                        ->hintAction(
                                            Action::make('forgetCrm')
                                                ->label(fn (Get $get): string => 'Remove saved '.(self::CRMS[$get('crm_driver')] ?? 'CRM').' login')
                                                ->color('danger')
                                                ->requiresConfirmation()
                                                ->modalDescription(fn (Get $get): string => $get('crm_driver') === $this->tenant->crm_driver
                                                    ? 'This disconnects the CRM. Nothing more will be logged to it until you enter its login again.'
                                                    : 'You will need to enter its login again to switch back to it.')
                                                ->visible(fn (Get $get): bool => $this->tenant->crmSettingsFor($get('crm_driver')) !== [])
                                                ->action(function (Get $get, Set $set): void {
                                                    $driver = $get('crm_driver');
                                                    $this->tenant->forgetCrm($driver);
                                                    $this->fillCrmFields($set, $this->tenant->crm_driver);
                                                    Notification::make()->success()->title('Removed the saved '.self::CRMS[$driver].' login.')->send();
                                                }),
                                        )
                                        ->afterStateUpdated(fn (?string $state, Set $set) => $this->fillCrmFields($set, $state))
                                        ->live(),
                                    TextInput::make('crm_url')
                                        ->label(fn (Get $get): string => $get('crm_driver') === 'salesforce' ? 'My Domain URL' : 'Site address')
                                        ->placeholder(fn (Get $get): string => $get('crm_driver') === 'salesforce' ? 'https://yourorg.my.salesforce.com' : 'https://www.example.org')
                                        ->helperText(fn (Get $get): string => $get('crm_driver') === 'salesforce'
                                            ? 'In Salesforce Setup, search for My Domain and copy the current My Domain URL.'
                                            : 'The address of the website CiviCRM runs on.')
                                        ->url()
                                        ->required(fn (Get $get): bool => filled($get('crm_driver')))
                                        ->visible(fn (Get $get): bool => filled($get('crm_driver'))),
                                    TextInput::make('crm_client_id')
                                        ->label('Consumer key')
                                        ->helperText('From an External Client App with OAuth on, the client credentials flow enabled, and a run-as user who can read contacts and create tasks.')
                                        ->required(fn (Get $get): bool => $get('crm_driver') === 'salesforce')
                                        ->visible(fn (Get $get): bool => $get('crm_driver') === 'salesforce'),
                                    TextInput::make('crm_api_key')
                                        ->label(fn (Get $get): string => $get('crm_driver') === 'salesforce' ? 'Consumer secret' : 'API key')
                                        ->password()
                                        ->placeholder(fn (Get $get): string => filled($this->tenant->crmSettingsFor($get('crm_driver'))['crm_api_key'] ?? null) ? 'Saved. Leave blank to keep it.' : '')
                                        ->helperText(fn (Get $get): string => $get('crm_driver') === 'salesforce'
                                            ? 'From the same app, under its OAuth settings.'
                                            : 'From the CiviCRM contact of the user the app acts as. That user needs the "authenticate with api key" permission.')
                                        ->dehydrated(fn (?string $state): bool => filled($state))
                                        ->visible(fn (Get $get): bool => filled($get('crm_driver'))),
                                    TextInput::make('crm_source_contact_id')
                                        ->label(fn (Get $get): string => $get('crm_driver') === 'salesforce' ? 'Assign activities to' : 'Organization contact ID')
                                        ->placeholder(fn (Get $get): string => $get('crm_driver') === 'salesforce' ? '005…' : '')
                                        ->helperText(fn (Get $get): string => $get('crm_driver') === 'salesforce'
                                            ? 'Optional. A Salesforce user ID (starts with 005). Leave blank to assign them to the app\'s run-as user.'
                                            : 'Activities are recorded between this contact (usually your organization) and the person.')
                                        ->numeric(fn (Get $get): bool => $get('crm_driver') !== 'salesforce')
                                        ->regex(fn (Get $get): ?string => $get('crm_driver') === 'salesforce' ? '/^005[A-Za-z0-9]{12}([A-Za-z0-9]{3})?$/' : null)
                                        ->visible(fn (Get $get): bool => filled($get('crm_driver'))),
                                    TextInput::make('crm_do_not_text_field')
                                        ->label('Do-not-text field')
                                        ->placeholder('Do_Not_Text__c')
                                        ->helperText('Optional. The API name of a checkbox field on Contact (and Lead) to tick when someone texts STOP. Salesforce has no standard one, so create it first. Leave blank to skip.')
                                        ->regex('/^[A-Za-z][A-Za-z0-9_]*$/')
                                        ->visible(fn (Get $get): bool => $get('crm_driver') === 'salesforce'),
                                ])
                                ->columns(2),

                        ]),
                ]),
        ]);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $officeHours = $this->tenant->office_hours ?? Organization::DEFAULT_OFFICE_HOURS;

        foreach (array_keys(self::DAYS) as $day) {
            $range = $officeHours[$day] ?? null;
            $data['hours'][$day] = [
                'open' => is_array($range),
                'from' => $range[0] ?? '09:00',
                'to' => $range[1] ?? '19:00',
            ];
        }

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $officeHours = [];

        foreach (array_keys(self::DAYS) as $day) {
            $row = $data['hours'][$day] ?? [];
            $officeHours[$day] = ! empty($row['open']) && $row['from'] && $row['to']
                ? [substr($row['from'], 0, 5), substr($row['to'], 0, 5)]
                : null;
        }

        $data['office_hours'] = $officeHours;
        unset($data['hours']);

        return $this->applyProviderChanges($data);
    }

    /**
     * Verifies new provider credentials and resolves the chosen number before anything is saved.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function applyProviderChanges(array $data): array
    {
        $tenant = $this->tenant;
        $provider = $data['telephony_provider'] ?? $tenant->telephony_provider;
        $providerChanged = $provider !== $tenant->telephony_provider;
        $numberField = $provider === TelnyxProvider::KEY ? 'telnyx_number_id' : 'twilio_number_sid';

        $probe = $tenant->replicate();
        $probe->fill(array_intersect_key($data, array_flip([
            'telephony_provider', 'twilio_account_sid', 'twilio_auth_token', 'twilio_number_sid',
            'telnyx_api_key', 'telnyx_public_key', 'telnyx_number_id',
        ])));

        $accountChanged = $providerChanged || ($provider === TelnyxProvider::KEY
            ? array_key_exists('telnyx_api_key', $data)
            : $probe->twilio_account_sid !== $tenant->twilio_account_sid || array_key_exists('twilio_auth_token', $data));
        $numberChanged = $providerChanged || ($data[$numberField] ?? null) !== $tenant->{$numberField};

        if (($tenant->voice_active || $tenant->sms_active) && ($accountChanged || $numberChanged)) {
            Notification::make()->danger()->title('Turn off the phone menu and texting inbox before changing the provider, account or number.')->send();

            throw new Halt;
        }

        if (! $probe->hasTelephony()) {
            $data['phone_number'] = null;

            return $data;
        }

        $account = $probe->telephony();

        try {
            if ($accountChanged) {
                $account->verify();
            }

            $data['phone_number'] = filled($data[$numberField] ?? null)
                ? $account->phoneNumberFor($data[$numberField])
                : null;
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->danger()->title("{$account->name()} did not accept those details.")
                ->body($provider === TelnyxProvider::KEY ? 'Check the API key and number.' : 'Check the Account SID, Auth Token and number.')
                ->send();

            throw new Halt;
        }

        return $data;
    }

    /**
     * The numbers in the saved account of this provider (only when it is the organization's saved provider).
     *
     * @return array<string, string>
     */
    private function numberOptions(string $provider): array
    {
        $tenant = $this->tenant;

        if ($tenant->telephony_provider !== $provider || ! $tenant->hasTelephony()) {
            return [];
        }

        $saved = $tenant->phoneNumberId()
            ? [$tenant->phoneNumberId() => (string) $tenant->phone_number]
            : [];

        try {
            return $tenant->telephony()->voiceNumbers() + $saved;
        } catch (Throwable $exception) {
            report($exception);

            return $saved;
        }
    }

    private function audioUpload(string $slot): FileUpload
    {
        return FileUpload::make("{$slot}_audio")
            ->label('Recording')
            ->disk('public')
            ->directory(fn (): string => "audio/{$this->tenant->uuid}")
            ->acceptedFileTypes(['audio/mpeg', 'audio/mp3', 'audio/wav', 'audio/x-wav', 'audio/wave'])
            ->maxSize(10240)
            ->helperText(fn (): HtmlString|string => $this->tenant->audioUrl($slot)
                ? new HtmlString('<audio controls preload="none" style="height:32px;margin-top:4px" src="'.e($this->tenant->audioUrl($slot)).'"></audio>')
                : 'MP3 or WAV. iPhone voice memos (.m4a) are not supported; use Record by phone instead.');
    }

    private function defaults(): Organization
    {
        return new Organization(['name' => $this->data['name'] ?? $this->tenant->name]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('status')
                ->label(fn (): string => match (app(LineSchedule::class)->statusAt($this->tenant)) {
                    LineStatus::Open => 'Right now, callers hear the menu',
                    LineStatus::AfterHours => 'Right now, callers hear the after-hours message',
                    LineStatus::Shabbos => 'Right now, callers hear the Shabbos message',
                    LineStatus::Closed => 'Right now, callers hear today\'s closed message',
                })
                ->color('gray')
                ->disabled(),

            PreviewCallAction::make(),

            Action::make('recordByPhone')
                ->label('Record by phone')
                ->color('gray')
                ->icon('heroicon-o-microphone')
                ->visible(fn (): bool => filled($this->tenant->phone_number))
                ->schema([
                    Select::make('slot')
                        ->label('Which message')
                        ->options(Organization::RECORDABLE)
                        ->default('greeting')
                        ->required(),
                    TextInput::make('phone')
                        ->label('Call me at')
                        ->tel()
                        ->default(fn (): string => PhoneNumber::display($this->tenant->extensions()->where('enabled', true)->value('phone')))
                        ->required(),
                ])
                ->modalDescription('We will call you from your organization\'s number. Record after the tone, listen back, and press 1 to save.')
                ->modalSubmitActionLabel('Call me')
                ->action(function (array $data): void {
                    $to = PhoneNumber::toE164($data['phone']);

                    if (! $to) {
                        Notification::make()->danger()->title('Enter a valid phone number.')->send();

                        return;
                    }

                    try {
                        $this->tenant->telephony()->callToRecord($to, $data['slot']);
                        Notification::make()->success()->title('Calling you now…')->body('Reload this page after you save the recording.')->send();
                    } catch (Throwable $exception) {
                        report($exception);
                        Notification::make()->danger()->title($this->tenant->telephony()->name().' could not place the call.')->body($exception->getMessage())->send();
                    }
                }),

            Action::make('testCrm')
                ->label('Test CRM connection')
                ->color('gray')
                ->visible(fn (): bool => CrmManager::for($this->tenant) !== null)
                ->action(function (): void {
                    try {
                        $name = CrmManager::for($this->tenant)->testConnection();
                        Notification::make()->success()->title("Connected to {$name}.")->send();
                    } catch (Throwable $exception) {
                        Notification::make()->danger()->title('Could not connect to the CRM.')->body($exception->getMessage())->send();
                    }
                }),

            Action::make('activateSms')
                ->label('Turn on texting inbox')
                ->color('success')
                ->requiresConfirmation()
                ->modalDescription(fn (): string => "Texts to {$this->tenant->phone_number} will arrive in the inbox instead of {$this->tenant->telephony()->name()}'s default handling.")
                ->visible(fn (): bool => ! (bool) $this->tenant->sms_active && filled($this->tenant->phoneNumberId()))
                ->action(function (): void {
                    $this->tenant->telephony()->activateSms();
                    Notification::make()->success()->title('The texting inbox is on.')->send();
                }),

            Action::make('deactivateSms')
                ->label('Turn off texting inbox')
                ->color('danger')
                ->requiresConfirmation()
                ->visible(fn (): bool => (bool) $this->tenant->sms_active)
                ->action(function (): void {
                    $this->tenant->telephony()->deactivateSms();
                    Notification::make()->success()->title('The texting inbox is off.')->send();
                }),

            Action::make('activate')
                ->label('Turn on phone menu')
                ->color('success')
                ->requiresConfirmation()
                ->modalDescription(fn (): string => "Calls to {$this->tenant->phone_number} will be answered by this menu right away.")
                ->visible(fn (): bool => ! (bool) $this->tenant->voice_active && filled($this->tenant->phoneNumberId()))
                ->action(function (): void {
                    $this->tenant->telephony()->activateVoice();
                    Notification::make()->success()->title('The phone menu is on.')->send();
                }),

            Action::make('deactivate')
                ->label('Turn off phone menu')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription(fn (): string => "Callers will get {$this->tenant->telephony()->name()}'s default \"not configured\" response until you turn it back on.")
                ->visible(fn (): bool => (bool) $this->tenant->voice_active)
                ->action(function (): void {
                    $this->tenant->telephony()->deactivateVoice();
                    Notification::make()->success()->title('The phone menu is off.')->send();
                }),
        ];
    }

    /**
     * Shows the chosen CRM's saved settings, or empty fields for one never set up. The secret stays
     * blank; leaving it blank keeps the saved one.
     */
    private function fillCrmFields(Set $set, ?string $driver): void
    {
        $settings = $this->tenant->crmSettingsFor($driver);

        foreach (['crm_url', 'crm_client_id', 'crm_source_contact_id', 'crm_do_not_text_field'] as $field) {
            $set($field, $settings[$field] ?? null);
        }

        $set('crm_driver', $driver);
        $set('crm_api_key', null);
    }
}
