<?php

namespace App\Filament\Pages;

use App\Models\Organization;
use App\Models\User;
use App\Notifications\TeamInvitation;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * Who can use the organization's inbox and settings. Admins add, change and remove staff and admins; only owners manage owners.
 */
class Team extends Page implements HasTable
{
    use InteractsWithTable;

    public const ROLES = [
        'staff' => 'Staff',
        'admin' => 'Admin',
        'owner' => 'Owner',
    ];

    private const ROLE_DESCRIPTIONS = [
        'staff' => 'Answers texts, calls and voicemails in the inbox.',
        'admin' => 'Also changes settings, the phone menu and the team.',
        'owner' => 'Also adds and removes other owners.',
    ];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Set up';

    protected static ?string $navigationLabel = 'Team';

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'Team';

    public static function canAccess(): bool
    {
        $organization = Filament::getTenant();

        return $organization instanceof Organization && (auth()->user()?->canManage($organization) ?? false);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => User::query()
                ->select('users.*', 'organization_user.role as team_role')
                ->join('organization_user', 'organization_user.user_id', '=', 'users.id')
                ->where('organization_user.organization_id', $this->organization()->getKey()))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('email')->searchable(),
                TextColumn::make('team_role')
                    ->label('Role')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::ROLES[$state] ?? Str::headline($state))
                    ->color(fn (string $state): string => match ($state) {
                        'owner' => 'warning',
                        'admin' => 'info',
                        default => 'gray',
                    }),
            ])
            ->headerActions([$this->addMemberAction()])
            ->recordActions([$this->changeRoleAction(), $this->removeAction()]);
    }

    private function addMemberAction(): Action
    {
        return Action::make('add')
            ->label('Add person')
            ->icon(Heroicon::OutlinedUserPlus)
            ->modalHeading('Add someone to the team')
            ->modalDescription('They get an email with a link to sign in. Someone new chooses a password first.')
            ->schema([
                TextInput::make('email')->email()->required()->maxLength(255),
                TextInput::make('name')
                    ->helperText('Only needed if they don\'t have a Shluchim Connect account yet.')
                    ->maxLength(255),
                $this->roleField()->default('staff'),
            ])
            ->action(function (array $data, Action $action): void {
                $organization = $this->organization();
                $this->authorizeRole($data['role']);

                $email = Str::lower(trim($data['email']));
                $user = User::where('email', $email)->first();

                if ($user && $organization->users()->whereKey($user)->exists()) {
                    Notification::make()->title("{$user->name} is already on the team.")->warning()->send();
                    $action->halt();
                }

                $setPasswordUrl = null;

                if (! $user) {
                    $user = User::create([
                        'name' => filled($data['name'] ?? null) ? $data['name'] : Str::before($email, '@'),
                        'email' => $email,
                        'password' => Str::password(32),
                    ]);
                    $setPasswordUrl = Filament::getResetPasswordUrl(Password::broker(Filament::getAuthPasswordBroker())->createToken($user), $user);
                }

                $organization->users()->attach($user, ['role' => $data['role']]);
                $user->notify(new TeamInvitation($organization, auth()->user()->name, $setPasswordUrl));

                Notification::make()->title("Added {$user->name}. They'll get an email to sign in.")->success()->send();
            });
    }

    private function changeRoleAction(): Action
    {
        return Action::make('changeRole')
            ->label('Change role')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (User $record): bool => $this->mayChange($record))
            ->fillForm(fn (User $record): array => ['role' => $record->team_role])
            ->schema([$this->roleField()])
            ->action(function (array $data, User $record, Action $action): void {
                abort_unless($this->mayChange($record), 403);
                $this->authorizeRole($data['role']);

                if ($record->team_role === 'owner' && $data['role'] !== 'owner' && $this->ownerCount() === 1) {
                    Notification::make()->title('Every organization needs at least one owner. Make someone else an owner first.')->danger()->send();
                    $action->halt();
                }

                $this->organization()->users()->updateExistingPivot($record->getKey(), ['role' => $data['role']]);

                Notification::make()->title("{$record->name} is now ".Str::lower(self::ROLES[$data['role']]).'.')->success()->send();
            });
    }

    private function removeAction(): Action
    {
        return Action::make('remove')
            ->label(fn (User $record): string => $record->is(auth()->user()) ? 'Leave' : 'Remove')
            ->icon(Heroicon::OutlinedUserMinus)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(fn (User $record): string => "{$record->name} will no longer see this organization's inbox. Their account stays, along with any other organizations they belong to.")
            ->visible(fn (User $record): bool => $this->mayChange($record))
            ->action(function (User $record, Action $action): void {
                abort_unless($this->mayChange($record), 403);

                if ($record->team_role === 'owner' && $this->ownerCount() === 1) {
                    Notification::make()->title('Every organization needs at least one owner. Make someone else an owner first.')->danger()->send();
                    $action->halt();
                }

                $this->organization()->users()->detach($record);

                Notification::make()->title("Removed {$record->name}.")->success()->send();

                if ($record->is(auth()->user())) {
                    $this->redirect(Filament::getUrl());
                }
            });
    }

    private function roleField(): Radio
    {
        return Radio::make('role')
            ->options(fn (): array => array_intersect_key(self::ROLES, array_flip($this->assignableRoles())))
            ->descriptions(self::ROLE_DESCRIPTIONS)
            ->in(fn (): array => $this->assignableRoles())
            ->required();
    }

    /**
     * @return list<string>
     */
    private function assignableRoles(): array
    {
        return $this->isOwner() ? ['staff', 'admin', 'owner'] : ['staff', 'admin'];
    }

    private function authorizeRole(string $role): void
    {
        abort_unless(in_array($role, $this->assignableRoles(), true), 403);
    }

    /**
     * Admins manage staff and admins; owners manage everyone.
     */
    private function mayChange(User $member): bool
    {
        return $member->team_role !== 'owner' || $this->isOwner();
    }

    private function isOwner(): bool
    {
        return auth()->user()->roleIn($this->organization()) === 'owner';
    }

    private function ownerCount(): int
    {
        return $this->organization()->users()->wherePivot('role', 'owner')->count();
    }

    private function organization(): Organization
    {
        /** @var Organization */
        return Filament::getTenant();
    }
}
