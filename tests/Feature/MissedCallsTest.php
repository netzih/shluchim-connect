<?php

namespace Tests\Feature;

use App\Models\Call;
use App\Models\Conversation;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeTwilioHttpClient;
use Tests\TestCase;
use Twilio\Http\Client as HttpClient;

class MissedCallsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
        $this->user = User::factory()->create();
        $this->organization->users()->attach($this->user, ['role' => 'staff']);
        Sanctum::actingAs($this->user);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function incomingCall(string $from, array $attributes = []): Call
    {
        return Call::create([
            'organization_id' => $this->organization->id,
            'call_sid' => 'CA'.fake()->unique()->numerify('########'),
            'from' => $from,
            'to' => '+13415550100',
            'status' => 'completed',
            ...$attributes,
        ]);
    }

    private function api(string $name): string
    {
        return route("api.v1.{$name}", ['organization' => $this->organization->slug]);
    }

    public function test_unanswered_calls_are_listed_once_per_caller(): void
    {
        Conversation::factory()->for($this->organization)->create(['phone' => '+15105550123', 'contact_name' => 'Miriam Levine']);
        $this->incomingCall('+15105550188', ['outcome' => null]);
        $this->incomingCall('+15105550123', ['outcome' => 'after_hours']);
        $this->travel(1)->minutes();
        $this->incomingCall('+15105550123', ['outcome' => 'voicemail']);
        $this->incomingCall('+15105550199', ['outcome' => 'answered', 'accepted' => true]);
        $this->incomingCall('+15105550177', ['outcome' => 'donation']);
        $this->incomingCall('+15105550166', ['outcome' => null, 'status' => 'in-progress']);
        $this->incomingCall('+15105550155', ['outcome' => 'after_hours'])->forceFill(['created_at' => now()->subDays(8)])->save();

        $this->getJson($this->api('missed-calls.index'))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Miriam Levine')
            ->assertJsonPath('data.0.calls', 2)
            ->assertJsonPath('data.0.what_happened', 'Went to voicemail')
            ->assertJsonPath('data.1.what_happened', 'Hung up before reaching anyone');

        $this->getJson(route('api.v1.me'))->assertJsonPath('organizations.0.missed_callers', 2);
    }

    public function test_calling_or_texting_back_takes_the_caller_off_the_list(): void
    {
        $this->organization->update(['sms_outbound_enabled' => true]);
        $this->app->instance(HttpClient::class, new FakeTwilioHttpClient(['Messages.json' => ['sid' => 'SMout1', 'status' => 'queued']]));
        $conversation = Conversation::factory()->for($this->organization)->create(['phone' => '+15105550123']);
        $this->incomingCall('+15105550123', ['outcome' => 'after_hours']);
        $this->incomingCall('+15105550188', ['outcome' => 'after_hours']);

        $this->postJson(route('api.v1.conversations.reply', ['organization' => $this->organization->slug, 'conversation' => $conversation->id]), ['body' => 'Sorry we missed you!'])
            ->assertCreated();

        $this->getJson($this->api('missed-calls.index'))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.phone', '+15105550188');
    }

    public function test_one_caller_or_everyone_can_be_cleared(): void
    {
        $first = $this->incomingCall('+15105550123', ['outcome' => 'after_hours']);
        $this->incomingCall('+15105550188', ['outcome' => 'shabbos']);
        $this->incomingCall('+15105550199', ['outcome' => 'shabbos']);

        $this->postJson($this->api('missed-calls.clear'), ['call_ids' => [$first->id]])->assertOk();
        $this->getJson($this->api('missed-calls.index'))->assertJsonCount(2, 'data');

        $this->postJson($this->api('missed-calls.clear'))->assertOk();
        $this->getJson($this->api('missed-calls.index'))->assertJsonCount(0, 'data');
    }

    public function test_another_organizations_missed_calls_stay_hidden(): void
    {
        Call::create(['organization_id' => Organization::factory()->create()->id, 'call_sid' => 'CAother', 'from' => '+15105550123', 'status' => 'completed']);

        $this->getJson($this->api('missed-calls.index'))->assertJsonCount(0, 'data');
    }
}
