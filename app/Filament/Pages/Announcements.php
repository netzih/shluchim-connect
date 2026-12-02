<?php

namespace App\Filament\Pages;

use App\Models\Announcement;
use App\Models\Organization;
use App\Services\Announcements as AnnouncementList;
use App\Support\PhoneNumber;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use RuntimeException;

/**
 * Texts to everyone who signed up by texting JOIN. Off until an admin confirms an approved campaign covers it.
 */
class Announcements extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?string $title = 'Announcements';

    protected static ?int $navigationSort = 1;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $organization = Filament::getTenant();

        return $organization instanceof Organization && (auth()->user()?->canManage($organization) ?? false);
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        $organization = $this->organization();

        return $schema->statePath('data')->components([
            Textarea::make('body')
                ->label('Message')
                ->placeholder('Menorah lighting Sunday at 4:30 at the mall. See you there!')
                ->rows(4)
                ->required()
                ->maxLength(Announcement::MAX_LENGTH)
                ->live(debounce: 500)
                ->helperText(fn (Get $get): string => 'People receive: "'.Announcement::textFor($organization, $get('body') ?: '…').'"'),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        $organization = $this->organization();
        $number = PhoneNumber::display($organization->phone_number) ?: 'your number';

        if (! $organization->announcements_enabled_at) {
            return $schema->components([
                Section::make('Announcements are off')
                    ->description("Send a text to everyone who signed up by texting JOIN to {$number}.")
                    ->schema([
                        Text::make('Carriers treat announcements as marketing. Your texting registration (A2P 10DLC campaign) has to be approved for them, with JOIN as the way people sign up. Sending announcements under a campaign that only covers replies can get your number blocked.'),
                        Text::make('Once your campaign covers announcements, turn them on with the button above.'),
                    ]),
            ]);
        }

        return $schema->components([
            Section::make(fn (): string => $this->subscriberSummary())
                ->description("People sign up by texting JOIN to {$number} and leave by replying STOP. Each announcement ends with \"".Announcement::OPT_OUT_FOOTER.'", and on Shabbos and Yom Tov it waits until after havdalah.')
                ->schema([
                    Text::make('Texting is off or replies aren\'t enabled yet, so nothing can be sent right now.')
                        ->visible(fn (): bool => ! $organization->sendsAnnouncements()),
                    Form::make([EmbeddedSchema::make('form')])
                        ->id('form')
                        ->livewireSubmitHandler('send')
                        ->footer([
                            Actions::make([
                                Action::make('send')
                                    ->label(fn (): string => 'Send to '.$this->subscriberSummary(short: true))
                                    ->requiresConfirmation()
                                    ->modalHeading('Send this announcement?')
                                    ->modalDescription(fn (): string => 'It goes to '.$this->subscriberSummary(short: true).' right away (after havdalah on Shabbos). Texts can\'t be unsent.')
                                    ->modalSubmitActionLabel('Send')
                                    ->disabled(fn (): bool => ! $organization->sendsAnnouncements() || $organization->announcementSubscribers()->doesntExist())
                                    ->action(fn () => $this->send()),
                            ]),
                        ]),
                ]),
            Section::make('Sent')->schema([EmbeddedTable::make()]),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => $this->organization()->announcements()->with('user')->getQuery())
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Sent')->dateTime('M j, Y g:i a')->timezone(fn (): string => $this->organization()->timezone),
                TextColumn::make('body')->label('Message')->wrap()->limit(120),
                TextColumn::make('recipients_count')->label('To')->numeric(),
                TextColumn::make('user.name')->label('By')->placeholder('—'),
            ])
            ->emptyStateHeading('Nothing sent yet');
    }

    public function send(): void
    {
        abort_unless(self::canAccess(), 403);

        $data = $this->form->getState();

        try {
            $announcement = app(AnnouncementList::class)->send($this->organization(), auth()->user(), $data['body']);
        } catch (RuntimeException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        }

        $this->form->fill();
        Notification::make()->success()->title("Sending to {$announcement->recipients_count} ".($announcement->recipients_count === 1 ? 'person' : 'people').'.')->send();
    }

    protected function getHeaderActions(): array
    {
        $organization = $this->organization();

        return [
            Action::make('turnOn')
                ->label('Turn on announcements')
                ->visible(fn (): bool => ! $organization->announcements_enabled_at)
                ->schema([
                    Checkbox::make('confirm')
                        ->label("I confirm {$organization->name} has a carrier-approved texting campaign (A2P 10DLC) that covers announcements to people who signed up by texting JOIN.")
                        ->accepted()
                        ->validationMessages(['accepted' => 'Announcements can only be turned on with an approved campaign that covers them.']),
                ])
                ->modalHeading('Turn on announcements')
                ->modalSubmitActionLabel('Turn on')
                ->action(function (): void {
                    $organization = $this->organization();
                    $organization->forceFill(['announcements_enabled_at' => now(), 'announcements_enabled_by' => auth()->id()])->save();
                    Notification::make()->success()->title('Announcements are on. People can now text JOIN to sign up.')->send();
                }),
            Action::make('turnOff')
                ->label('Turn off announcements')
                ->color('gray')
                ->visible(fn (): bool => (bool) $organization->announcements_enabled_at)
                ->requiresConfirmation()
                ->modalDescription('JOIN stops signing people up, and announcements still waiting to go out are dropped. Everyone stays on the list for when you turn it back on.')
                ->action(function (): void {
                    $this->organization()->forceFill(['announcements_enabled_at' => null, 'announcements_enabled_by' => null])->save();
                    Notification::make()->success()->title('Announcements are off.')->send();
                }),
        ];
    }

    private function subscriberSummary(bool $short = false): string
    {
        $count = $this->organization()->announcementSubscribers()->count();
        $people = $count === 1 ? '1 person' : number_format($count).' people';

        return $short ? $people : "{$people} signed up";
    }

    private function organization(): Organization
    {
        /** @var Organization $organization */
        $organization = Filament::getTenant();

        return $organization;
    }
}
