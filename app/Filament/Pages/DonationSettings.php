<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Donations\DonationResource;
use App\Models\Organization;
use App\Payments\PaymentManager;
use App\Payments\StripeGateway;
use App\Support\PhoneNumber;
use App\Telephony\TwilioProvider;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * How one organization takes donations: its own PayArc or Stripe account, suggested amounts, receipts,
 * and the phone menu option.
 */
class DonationSettings extends Page
{
    protected static ?string $title = 'Donation settings';

    protected static bool $shouldRegisterNavigation = false;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $organization = Filament::getTenant();

        return $organization instanceof Organization && (auth()->user()?->canManage($organization) ?? false);
    }

    public function mount(): void
    {
        $organization = $this->organization();

        $this->form->fill([
            ...$organization->only([
                'donations_enabled', 'payment_processor', 'payarc_client_id', 'payarc_sandbox', 'stripe_publishable_key',
                'receipt_sender', 'legal_name', 'ein', 'donate_digit', 'phone_pay_connector',
            ]),
            'donation_amounts' => implode(', ', $organization->suggestedAmounts()),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $organization = $this->organization();

        return $schema->statePath('data')->components([
            Section::make('Payment processor')
                ->description('Donations go straight to this organization\'s own account. Card numbers are typed into the processor\'s secure fields and never reach this app.')
                ->schema([
                    Toggle::make('donations_enabled')->label('Take donations')->columnSpanFull(),
                    Select::make('payment_processor')
                        ->label('Processor')
                        ->options(PaymentManager::PROCESSORS)
                        ->required(fn (Get $get): bool => (bool) $get('donations_enabled'))
                        ->live(),
                    Toggle::make('payarc_sandbox')
                        ->label('Sandbox (test) account')
                        ->visible(fn (Get $get): bool => $get('payment_processor') === 'payarc'),
                    TextInput::make('payarc_client_id')
                        ->label('Client ID')
                        ->helperText('Public. Used by the card fields on the donate page.')
                        ->required(fn (Get $get): bool => $get('payment_processor') === 'payarc' && $get('donations_enabled'))
                        ->visible(fn (Get $get): bool => $get('payment_processor') === 'payarc'),
                    TextInput::make('payarc_bearer_token')
                        ->label('API bearer token')
                        ->password()
                        ->placeholder(fn (): string => filled($organization->payarc_bearer_token) ? 'Saved. Leave blank to keep it.' : '')
                        ->required(fn (Get $get): bool => $get('payment_processor') === 'payarc' && $get('donations_enabled') && blank($organization->payarc_bearer_token))
                        ->dehydrated(fn (?string $state): bool => filled($state))
                        ->visible(fn (Get $get): bool => $get('payment_processor') === 'payarc'),
                    TextInput::make('stripe_publishable_key')
                        ->label('Publishable key')
                        ->placeholder('pk_live_…')
                        ->required(fn (Get $get): bool => $get('payment_processor') === 'stripe' && $get('donations_enabled'))
                        ->visible(fn (Get $get): bool => $get('payment_processor') === 'stripe'),
                    TextInput::make('stripe_secret_key')
                        ->label('Secret key')
                        ->password()
                        ->placeholder(fn (): string => filled($organization->stripe_secret_key) ? 'Saved. Leave blank to keep it.' : 'sk_live_… or a restricted key')
                        ->helperText('A restricted key works if it can write PaymentIntents and Customers and read Balance.')
                        ->required(fn (Get $get): bool => $get('payment_processor') === 'stripe' && $get('donations_enabled') && blank($organization->stripe_secret_key))
                        ->dehydrated(fn (?string $state): bool => filled($state))
                        ->visible(fn (Get $get): bool => $get('payment_processor') === 'stripe'),
                ])
                ->columns(2),

            Section::make('Donate page and texting')
                ->description(fn (): HtmlString => new HtmlString(
                    'Donors can text <strong>GIVE</strong> (or GIVE 36) to '.e(PhoneNumber::display($organization->phone_number) ?: 'your number')
                    .'. They get a link to the donate page, or, with a saved card, a "reply 1 to confirm" text.'
                    .($organization->takesDonations() ? ' Donate page: <a class="underline" target="_blank" href="'.e(route('give.show', ['organization' => $organization->slug])).'">'.e(route('give.show', ['organization' => $organization->slug])).'</a>' : '')
                ))
                ->schema([
                    TextInput::make('donation_amounts')
                        ->label('Suggested amounts')
                        ->helperText('Whole dollars, separated by commas.')
                        ->placeholder('18, 36, 72, 180, 360')
                        ->regex('/^\s*\d{1,6}(\s*,\s*\d{1,6}){0,7}\s*$/')
                        ->validationMessages(['regex' => 'Enter up to eight whole-dollar amounts separated by commas.']),
                ]),

            Section::make('Receipts')
                ->schema([
                    Radio::make('receipt_sender')
                        ->label('Who emails the tax receipt')
                        ->options([
                            'app' => 'This app, in the organization\'s name',
                            'crm' => 'CiviCRM (the gift is recorded as a contribution and CiviCRM sends its receipt)',
                        ])
                        ->disableOptionWhen(fn (string $value): bool => $value === 'crm' && $organization->crm_driver !== 'civicrm')
                        ->helperText($organization->crm_driver === 'civicrm' ? null : 'CiviCRM receipts need CiviCRM connected under Settings.')
                        ->required()
                        ->live(),
                    TextInput::make('legal_name')
                        ->label('Legal name on receipts')
                        ->placeholder($organization->name)
                        ->maxLength(190)
                        ->visible(fn (Get $get): bool => $get('receipt_sender') === 'app'),
                    TextInput::make('ein')
                        ->label('EIN')
                        ->placeholder('12-3456789')
                        ->regex('/^\d{2}-?\d{7}$/')
                        ->helperText('Shown on receipts with the 501(c)(3) statement.')
                        ->visible(fn (Get $get): bool => $get('receipt_sender') === 'app'),
                ])
                ->columns(2),

            Section::make('Phone menu')
                ->schema([
                    Select::make('donate_digit')
                        ->label('Menu key for donations')
                        ->placeholder('Not in the menu')
                        ->options(fn (): array => collect(range(0, 9))
                            ->reject(fn (int $digit): bool => $digit === $organization->voicemail_digit || $organization->extensions()->where('digit', $digit)->exists())
                            ->mapWithKeys(fn (int $digit): array => [$digit => (string) $digit])
                            ->all())
                        ->helperText('Callers hear "To make a donation, press …". They can get a link by text (needs text replies turned on), or enter a card if card entry is set up below. With neither, the option stays out of the menu. If your greeting is recorded and the menu doesn\'t read the options, mention this key in your recording.'),
                    TextInput::make('phone_pay_connector')
                        ->label('Twilio Pay Connector name')
                        ->placeholder('Default')
                        ->helperText('Optional. Lets callers enter a card by keypad. In the Twilio Console, install a Pay Connector (Voice > Pay Connectors) and enter its unique name here. It can be a different processor from the one above, such as Stripe\'s connector when you use PayArc: phone gifts are then paid out by Stripe (filter donations by source "Phone"). Twilio also requires PCI Mode (Voice > Settings): it is permanent and hides card details from all of this Twilio account\'s logs.')
                        ->visible($organization->telephony_provider === TwilioProvider::KEY),
                ])
                ->columns(2),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([Action::make('save')->label('Save')->submit('save')]),
                ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);

        $data = $this->form->getState();
        $organization = $this->organization();

        $data['donation_amounts'] = filled($data['donation_amounts'] ?? null)
            ? array_values(array_unique(array_map('intval', preg_split('/\s*,\s*/', trim($data['donation_amounts'])))))
            : null;
        $data['ein'] = filled($data['ein'] ?? null) ? substr(preg_replace('/\D/', '', $data['ein']), 0, 2).'-'.substr(preg_replace('/\D/', '', $data['ein']), 2) : null;
        $data['phone_pay_connector'] = filled($data['phone_pay_connector'] ?? null) ? trim($data['phone_pay_connector']) : null;

        $probe = $organization->replicate()->fill($data);
        $credentialsChanged = $probe->payment_processor !== $organization->payment_processor
            || collect(['payarc_client_id', 'payarc_bearer_token', 'payarc_sandbox', 'stripe_publishable_key', 'stripe_secret_key'])
                ->contains(fn (string $field): bool => array_key_exists($field, $data) && $data[$field] !== $organization->getAttribute($field));

        if ($credentialsChanged && $gateway = PaymentManager::for($probe)) {
            try {
                $gateway->verifyCredentials();
            } catch (Throwable $exception) {
                report($exception);
                Notification::make()->danger()->title("{$gateway->name()} did not accept those details.")->body($exception->getMessage())->send();

                return;
            }
        }

        if (($data['donations_enabled'] ?? false) && ! PaymentManager::for($probe)) {
            Notification::make()->danger()->title('Connect a payment processor before turning donations on.')->send();

            return;
        }

        $organization->update($data);

        if ($credentialsChanged && ($gateway = PaymentManager::for($organization)) instanceof StripeGateway) {
            try {
                $gateway->registerWalletDomain((string) parse_url(config('app.url'), PHP_URL_HOST));
            } catch (Throwable $exception) {
                report($exception);
                Notification::make()->warning()->title('Saved, but Stripe did not enable Apple Pay and Google Pay for this site.')->body($exception->getMessage())->send();

                return;
            }
        }

        Notification::make()->success()->title('Donation settings saved.')->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('donations')->label('View donations')->color('gray')->url(DonationResource::getUrl()),
        ];
    }

    private function organization(): Organization
    {
        /** @var Organization */
        return Filament::getTenant();
    }
}
