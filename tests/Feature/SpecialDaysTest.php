<?php

namespace Tests\Feature;

use App\Filament\Resources\SpecialDays\Pages\CreateSpecialDay;
use App\Models\Call;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\SpecialDay;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;
use Twilio\Security\RequestValidator;

class SpecialDaysTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create(['name' => 'Chabad House', 'greeting' => 'Welcome to the Chabad House.']);
        Extension::factory()->for($this->organization)->create(['digit' => 1, 'name' => 'Rabbi Mendel']);
    }

    private function at(string $localTime): void
    {
        $this->travelTo(CarbonImmutable::parse($localTime, 'America/Los_Angeles'));
    }

    private function incomingCall(): TestResponse
    {
        $url = route('voice.incoming', ['provider' => 'twilio', 'organization' => $this->organization]);
        $params = ['CallSid' => 'CA'.fake()->unique()->numerify('######'), 'From' => '+14155550123', 'To' => '+13415550100'];
        $signature = (new RequestValidator('test-auth-token'))->computeSignature($url, $params);

        return $this->post($url, $params, ['X-Twilio-Signature' => $signature]);
    }

    public function test_a_closed_day_plays_its_message_and_offers_voicemail(): void
    {
        SpecialDay::factory()->for($this->organization)->create(['name' => 'Thanksgiving', 'starts_on' => '2026-11-26', 'ends_on' => '2026-11-27']);
        $this->at('2026-11-27 11:00');

        $this->incomingCall()
            ->assertSee('Our office is closed today for Thanksgiving.')
            ->assertSee('/voice/voicemail', false)
            ->assertDontSee('Welcome to the Chabad House.');

        $this->assertSame('closed', Call::sole()->outcome);
    }

    public function test_a_closed_day_can_have_its_own_message(): void
    {
        SpecialDay::factory()->for($this->organization)->create(['starts_on' => '2026-11-26', 'message' => 'We are at the Kinus this week.']);
        $this->at('2026-11-26 11:00');

        $this->incomingCall()->assertSee('We are at the Kinus this week.');
    }

    public function test_the_line_is_normal_again_after_the_closed_days(): void
    {
        SpecialDay::factory()->for($this->organization)->create(['starts_on' => '2026-11-26', 'ends_on' => '2026-11-27']);
        $this->at('2026-11-30 11:00');

        $this->incomingCall()->assertSee('Welcome to the Chabad House.')->assertSee('To reach Rabbi Mendel, press 1.');
    }

    public function test_a_holiday_greeting_comes_back_every_year_and_is_followed_by_the_menu(): void
    {
        SpecialDay::factory()->for($this->organization)->greeting('chanukah', 'Chanukah')->create();

        foreach (['2026-12-07 11:00', '2027-12-27 11:00'] as $chanukahDay) {
            $this->at($chanukahDay);

            $this->incomingCall()
                ->assertSee('Thank you for calling Chabad House, and happy Chanukah!')
                ->assertSee('To reach Rabbi Mendel, press 1.')
                ->assertDontSee('Welcome to the Chabad House.');
        }

        $this->at('2027-01-20 11:00');
        $this->incomingCall()->assertSee('Welcome to the Chabad House.');
    }

    public function test_a_closure_wins_over_a_greeting_and_switched_off_days_are_skipped(): void
    {
        SpecialDay::factory()->for($this->organization)->greeting('chanukah', 'Chanukah')->create();
        SpecialDay::factory()->for($this->organization)->create(['name' => 'Staff retreat', 'starts_on' => '2026-12-08', 'enabled' => false]);
        SpecialDay::factory()->for($this->organization)->create(['name' => 'the Kinus', 'starts_on' => '2026-12-07']);

        $this->at('2026-12-07 11:00');
        $this->incomingCall()->assertSee('closed today for the Kinus')->assertDontSee('happy Chanukah');

        $this->at('2026-12-08 11:00');
        $this->incomingCall()->assertSee('happy Chanukah')->assertDontSee('Staff retreat');
    }

    public function test_the_inbox_says_the_office_is_closed_for_the_day(): void
    {
        $user = User::factory()->create();
        $this->organization->users()->attach($user, ['role' => 'staff']);
        SpecialDay::factory()->for($this->organization)->create(['name' => 'Thanksgiving', 'starts_on' => '2026-11-26']);
        $this->at('2026-11-26 11:00');
        Sanctum::actingAs($user);

        $this->getJson(route('api.v1.me'))
            ->assertJsonPath('organizations.0.line.status', 'closed')
            ->assertJsonPath('organizations.0.line.special_day', 'Thanksgiving');
    }

    public function test_an_admin_can_add_a_yearly_holiday_greeting(): void
    {
        $owner = User::factory()->create();
        $this->organization->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->organization);
        Filament::bootCurrentPanel();

        Livewire::test(CreateSpecialDay::class)
            ->fillForm(['name' => 'Chanukah', 'kind' => 'greeting', 'repeats' => 'holiday', 'holiday' => 'chanukah', 'starts_on' => '2026-01-01'])
            ->call('create')
            ->assertHasNoFormErrors();

        $day = SpecialDay::sole();
        $this->assertSame('chanukah', $day->holiday);
        $this->assertNull($day->starts_on);
        $this->assertSame($this->organization->id, $day->organization_id);
    }
}
