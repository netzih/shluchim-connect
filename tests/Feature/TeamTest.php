<?php

namespace Tests\Feature;

use App\Filament\Pages\Team;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\TeamInvitation;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class TeamTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
        $this->owner = User::factory()->create(['name' => 'Rabbi Owner']);
        $this->organization->users()->attach($this->owner, ['role' => 'owner']);

        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->organization);
        Filament::bootCurrentPanel();
    }

    public function test_adding_someone_new_creates_their_account_and_emails_a_set_password_link(): void
    {
        Notification::fake();

        Livewire::test(Team::class)
            ->callAction(TestAction::make('add')->table(), ['email' => 'New.Staff@Example.com', 'name' => 'Mendel', 'role' => 'staff'])
            ->assertHasNoErrors();

        $user = User::where('email', 'new.staff@example.com')->firstOrFail();
        $this->assertSame('Mendel', $user->name);
        $this->assertSame('staff', $user->roleIn($this->organization));
        Notification::assertSentTo($user, TeamInvitation::class, fn (TeamInvitation $invitation): bool => $invitation->setPasswordUrl !== null);
    }

    public function test_adding_someone_with_an_account_keeps_their_password(): void
    {
        Notification::fake();
        $existing = User::factory()->create(['email' => 'existing@example.com']);
        $passwordHash = $existing->password;

        Livewire::test(Team::class)
            ->callAction(TestAction::make('add')->table(), ['email' => 'existing@example.com', 'role' => 'admin'])
            ->assertHasNoErrors();

        $this->assertSame('admin', $existing->roleIn($this->organization));
        $this->assertSame($passwordHash, $existing->fresh()->password);
        Notification::assertSentTo($existing, TeamInvitation::class, fn (TeamInvitation $invitation): bool => $invitation->setPasswordUrl === null);
    }

    public function test_adding_someone_already_on_the_team_changes_nothing(): void
    {
        Notification::fake();

        Livewire::test(Team::class)
            ->callAction(TestAction::make('add')->table(), ['email' => $this->owner->email, 'role' => 'staff']);

        $this->assertSame('owner', $this->owner->roleIn($this->organization));
        Notification::assertNothingSent();
    }

    public function test_the_last_owner_cannot_be_demoted_or_removed(): void
    {
        Livewire::test(Team::class)
            ->callAction(TestAction::make('changeRole')->table($this->owner), ['role' => 'staff']);

        Livewire::test(Team::class)
            ->callAction(TestAction::make('remove')->table($this->owner));

        $this->assertSame('owner', $this->owner->roleIn($this->organization));
    }

    public function test_an_owner_can_be_removed_when_another_owner_remains(): void
    {
        $secondOwner = User::factory()->create();
        $this->organization->users()->attach($secondOwner, ['role' => 'owner']);

        Livewire::test(Team::class)
            ->callAction(TestAction::make('remove')->table($secondOwner));

        $this->assertNull($secondOwner->roleIn($this->organization));
        $this->assertNotNull($secondOwner->fresh());
    }

    public function test_admins_cannot_change_owners_or_make_new_owners(): void
    {
        $admin = User::factory()->create();
        $staff = User::factory()->create();
        $this->organization->users()->attach($admin, ['role' => 'admin']);
        $this->organization->users()->attach($staff, ['role' => 'staff']);
        $this->actingAs($admin);

        Livewire::test(Team::class)
            ->assertActionHidden(TestAction::make('changeRole')->table($this->owner))
            ->assertActionHidden(TestAction::make('remove')->table($this->owner))
            ->callAction(TestAction::make('changeRole')->table($staff), ['role' => 'owner'])
            ->assertHasFormErrors(['role']);

        $this->assertSame('staff', $staff->roleIn($this->organization));
    }

    public function test_admins_can_promote_staff(): void
    {
        $admin = User::factory()->create();
        $staff = User::factory()->create();
        $this->organization->users()->attach($admin, ['role' => 'admin']);
        $this->organization->users()->attach($staff, ['role' => 'staff']);
        $this->actingAs($admin);

        Livewire::test(Team::class)
            ->callAction(TestAction::make('changeRole')->table($staff), ['role' => 'admin'])
            ->assertHasNoErrors();

        $this->assertSame('admin', $staff->roleIn($this->organization));
    }

    public function test_staff_cannot_open_the_team_page(): void
    {
        $staff = User::factory()->create();
        $this->organization->users()->attach($staff, ['role' => 'staff']);
        $this->actingAs($staff);

        $this->assertFalse(Team::canAccess());
    }

    public function test_members_of_other_organizations_are_not_listed(): void
    {
        $outsider = User::factory()->create();
        Organization::factory()->create()->users()->attach($outsider, ['role' => 'owner']);

        Livewire::test(Team::class)
            ->assertCanSeeTableRecords([$this->owner])
            ->assertCanNotSeeTableRecords([$outsider]);
    }
}
