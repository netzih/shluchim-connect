<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Tenancy\EditOrganization;
use App\Filament\Resources\Extensions\Pages\CreateExtension;
use App\Filament\Resources\Extensions\Pages\ListExtensions;
use App\Filament\Resources\SavedReplies\Pages\CreateSavedReply;
use App\Filament\Widgets\ActivityStats;
use App\Filament\Widgets\MenuOptionActivity;
use App\Filament\Widgets\TeamActivity;
use App\Models\Call;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use App\Models\Voicemail;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\FakeTwilioHttpClient;
use Tests\TestCase;
use Twilio\Http\Client as TwilioHttpClient;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create(['name' => 'Chabad Test Center']);
        $this->owner = User::factory()->create();
        $this->organization->users()->attach($this->owner, ['role' => 'owner']);

        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->organization);
        Filament::bootCurrentPanel();
    }

    public function test_owner_can_add_a_saved_reply(): void
    {
        Livewire::test(CreateSavedReply::class)
            ->fillForm(['title' => 'Directions', 'body' => 'We are at 12 Main Street, {first name}.'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('saved_replies', ['organization_id' => $this->organization->id, 'title' => 'Directions']);
    }

    public function test_call_me_to_hear_it_rings_the_staff_member_with_the_chosen_message(): void
    {
        $twilio = new FakeTwilioHttpClient(['Calls.json' => ['sid' => 'CApreview']]);
        $this->app->instance(TwilioHttpClient::class, $twilio);

        Livewire::test(ListExtensions::class)
            ->callAction('previewCall', ['as' => 'after_hours', 'phone' => '510-555-0110'])
            ->assertHasNoActionErrors();

        $this->assertStringContainsString('Calls.json', $twilio->requests[0]['url']);
        $this->assertSame('+15105550110', $twilio->requests[0]['data']['To']);
        $this->assertStringContainsString('/voice/preview?as=after_hours', $twilio->requests[0]['data']['Url']);
    }

    public function test_owner_can_make_a_menu_option_ring_several_phones(): void
    {
        $undoRepeaterFake = Repeater::fake();

        Livewire::test(CreateExtension::class)
            ->fillForm(['digit' => 3, 'name' => 'the office', 'phone' => '510-555-3121', 'also_ring' => [['phone' => '510-555-3122'], ['phone' => '(510) 555-3123']], 'enabled' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $undoRepeaterFake();
        $this->assertSame(['+15105553122', '+15105553123'], Extension::where('digit', 3)->sole()->also_ring);
    }

    public function test_the_activity_page_shows_this_weeks_numbers(): void
    {
        $extension = Extension::factory()->for($this->organization)->create(['digit' => 1, 'name' => 'Rabbi Test']);
        Call::create(['organization_id' => $this->organization->id, 'call_sid' => 'CA1', 'from' => '+15105550123', 'extension_id' => $extension->id, 'accepted' => true, 'outcome' => 'answered']);

        $this->get(Dashboard::getUrl())->assertOk()->assertSee('Activity');

        Livewire::test(ActivityStats::class, ['pageFilters' => ['period' => 'this_week']])
            ->assertSee('Calls in')
            ->assertSee('1 answered');
        Livewire::test(MenuOptionActivity::class, ['pageFilters' => ['period' => 'this_week']])
            ->assertCanSeeTableRecords([$extension])
            ->assertTableColumnStateSet('answered_count', 1, $extension);
        Livewire::test(TeamActivity::class, ['pageFilters' => ['period' => 'last_month']])
            ->assertCanSeeTableRecords([$this->owner]);
    }

    public function test_owner_can_save_office_hours(): void
    {
        Livewire::test(EditOrganization::class)
            ->set('data.hours.7.open', false)
            ->set('data.hours.1.from', '10:00')
            ->set('data.hours.1.to', '18:00')
            ->call('save')
            ->assertHasNoErrors();

        $hours = $this->organization->fresh()->office_hours;
        $this->assertNull($hours['7']);
        $this->assertSame(['10:00', '18:00'], $hours['1']);
    }

    public function test_owner_can_turn_on_the_emergency_line(): void
    {
        Livewire::test(EditOrganization::class)
            ->set('data.emergency_enabled', true)
            ->set('data.emergency_digit', 8)
            ->set('data.emergency_phone', '510-555-0999')
            ->call('save')
            ->assertHasNoErrors();

        $organization = $this->organization->fresh();
        $this->assertTrue($organization->emergency_enabled);
        $this->assertSame(8, $organization->emergency_digit);
        $this->assertSame('+15105550999', $organization->emergency_phone);
    }

    public function test_the_emergency_line_needs_a_valid_number(): void
    {
        Livewire::test(EditOrganization::class)
            ->set('data.emergency_enabled', true)
            ->set('data.emergency_phone', '')
            ->call('save')
            ->assertHasErrors(['data.emergency_phone' => 'required']);

        Livewire::test(EditOrganization::class)
            ->set('data.emergency_enabled', true)
            ->set('data.emergency_phone', '123')
            ->call('save')
            ->assertHasErrors(['data.emergency_phone']);
    }

    public function test_saving_without_a_new_token_keeps_the_saved_token(): void
    {
        Livewire::test(EditOrganization::class)
            ->set('data.name', 'Renamed Center')
            ->call('save')
            ->assertHasNoErrors();

        $organization = $this->organization->fresh();
        $this->assertSame('Renamed Center', $organization->name);
        $this->assertSame('test-auth-token', $organization->twilio_auth_token);
    }

    public function test_owner_can_connect_salesforce(): void
    {
        Livewire::test(EditOrganization::class)
            ->set('data.crm_driver', 'salesforce')
            ->set('data.crm_url', 'https://acme.my.salesforce.com')
            ->set('data.crm_client_id', 'consumer-key')
            ->set('data.crm_api_key', 'consumer-secret')
            ->set('data.crm_source_contact_id', '005000000000001AAA')
            ->set('data.crm_do_not_text_field', 'Do_Not_Text__c')
            ->call('save')
            ->assertHasNoErrors();

        $organization = $this->organization->fresh();
        $this->assertSame('salesforce', $organization->crm_driver);
        $this->assertSame('consumer-key', $organization->crm_client_id);
        $this->assertSame('consumer-secret', $organization->crm_api_key);
        $this->assertSame('005000000000001AAA', $organization->crm_source_contact_id);
        $this->assertSame('Do_Not_Text__c', $organization->crm_do_not_text_field);
    }

    public function test_salesforce_needs_a_consumer_key_and_a_user_id_for_the_owner(): void
    {
        Livewire::test(EditOrganization::class)
            ->set('data.crm_driver', 'salesforce')
            ->set('data.crm_url', 'https://acme.my.salesforce.com')
            ->set('data.crm_source_contact_id', '257')
            ->call('save')
            ->assertHasErrors(['data.crm_client_id' => 'required', 'data.crm_source_contact_id' => 'regex']);
    }

    public function test_switching_crms_in_settings_brings_back_the_saved_login(): void
    {
        $this->organization->update([
            'crm_driver' => 'salesforce', 'crm_url' => 'https://acme.my.salesforce.com', 'crm_client_id' => 'consumer-key', 'crm_api_key' => 'consumer-secret',
        ]);
        $this->organization->update(['crm_driver' => 'civicrm', 'crm_url' => 'https://crm.example.org', 'crm_api_key' => 'civi-key', 'crm_source_contact_id' => '1']);

        Livewire::test(EditOrganization::class)
            ->assertSee('Your Salesforce login is saved for when you switch back.')
            ->set('data.crm_driver', 'salesforce')
            ->assertSet('data.crm_url', 'https://acme.my.salesforce.com')
            ->assertSet('data.crm_client_id', 'consumer-key')
            ->assertSet('data.crm_source_contact_id', null)
            ->call('save')
            ->assertHasNoErrors();

        $organization = $this->organization->fresh();
        $this->assertSame('salesforce', $organization->crm_driver);
        $this->assertSame('consumer-secret', $organization->crm_api_key);
        $this->assertSame('civi-key', $organization->crmSettingsFor('civicrm')['crm_api_key']);
    }

    public function test_owner_can_remove_a_saved_crm_login(): void
    {
        $this->organization->update(['crm_driver' => 'civicrm', 'crm_url' => 'https://crm.example.org', 'crm_api_key' => 'civi-key']);

        Livewire::test(EditOrganization::class)
            ->callAction(TestAction::make('forgetCrm')->schemaComponent('crm_driver'))
            ->assertSet('data.crm_driver', null)
            ->assertSet('data.crm_url', null);

        $organization = $this->organization->fresh();
        $this->assertNull($organization->crm_driver);
        $this->assertSame([], $organization->crmSettingsFor('civicrm'));
    }

    public function test_staff_cannot_open_settings(): void
    {
        $staff = User::factory()->create();
        $this->organization->users()->attach($staff, ['role' => 'staff']);

        $this->actingAs($staff);
        $this->assertFalse(EditOrganization::canView($this->organization));
    }

    public function test_menu_option_phone_numbers_are_stored_in_international_format(): void
    {
        Livewire::test(CreateExtension::class)
            ->fillForm(['digit' => 1, 'name' => 'Rabbi Test', 'phone' => '510-555-3121', 'enabled' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('extensions', ['organization_id' => $this->organization->id, 'phone' => '+15105553121']);
    }

    public function test_menu_keys_must_be_unique_within_an_organization(): void
    {
        Extension::factory()->for($this->organization)->create(['digit' => 1]);

        Livewire::test(CreateExtension::class)
            ->fillForm(['digit' => 1, 'name' => 'Someone', 'phone' => '510-555-0000'])
            ->call('create')
            ->assertHasFormErrors(['digit' => 'unique']);
    }

    public function test_a_menu_option_cannot_use_the_voicemail_key(): void
    {
        $this->organization->update(['voicemail_digit' => 7]);

        Livewire::test(CreateExtension::class)
            ->fillForm(['digit' => 7, 'name' => 'Someone', 'phone' => '510-555-0000'])
            ->call('create')
            ->assertHasFormErrors(['digit']);
    }

    public function test_the_voicemail_key_cannot_clash_with_a_menu_option(): void
    {
        Extension::factory()->for($this->organization)->create(['digit' => 2]);

        Livewire::test(EditOrganization::class)
            ->set('data.voicemail_digit', 2)
            ->call('save')
            ->assertHasErrors(['data.voicemail_digit']);

        Livewire::test(EditOrganization::class)
            ->set('data.voicemail_digit', 7)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(7, $this->organization->fresh()->voicemail_digit);
    }

    public function test_other_organizations_menu_options_are_not_listed(): void
    {
        $mine = Extension::factory()->for($this->organization)->create(['name' => 'Mine']);
        $theirs = $this->outsideTenant(fn () => Extension::factory()->create(['name' => 'Theirs']));

        Livewire::test(ListExtensions::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs]);
    }

    public function test_voicemail_audio_is_only_served_to_members_of_the_organization(): void
    {
        Http::fake();
        $voicemail = $this->outsideTenant(fn () => Voicemail::create([
            'organization_id' => Organization::factory()->create()->id,
            'recording_sid' => 'RE9',
            'recording_url' => 'https://api.twilio.com/rec/RE9',
        ]));

        $this->outsideTenant(fn () => $this->get(route('voicemails.audio', $voicemail))->assertForbidden());
        Http::assertNothingSent();
    }

    /**
     * Filament assigns new records to the current tenant, so records for another organization are created without one.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function outsideTenant(callable $callback): mixed
    {
        Filament::setTenant(null);

        try {
            return $callback();
        } finally {
            Filament::setTenant($this->organization);
        }
    }
}
