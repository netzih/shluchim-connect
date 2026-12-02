<?php

namespace Tests\Feature;

use App\Models\Call;
use App\Models\Conversation;
use App\Models\Donation;
use App\Models\Message;
use App\Models\Organization;
use App\Models\User;
use App\Services\ActivityReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActivityReportTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'America/Los_Angeles'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function incomingCall(array $attributes): Call
    {
        return Call::create(['organization_id' => $this->organization->id, 'call_sid' => 'CA'.fake()->unique()->numerify('######'), 'from' => '+15105550123', 'status' => 'completed', ...$attributes]);
    }

    public function test_this_week_starts_on_sunday_in_the_organizations_time_zone(): void
    {
        [$from, $to] = ActivityReport::range($this->organization, 'this_week');

        $this->assertSame('2026-11-29 08:00:00', $from->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-02 18:00:00', $to->format('Y-m-d H:i:s'));

        [$from, $to] = ActivityReport::range($this->organization, 'last_month');
        $this->assertSame('2026-11-01', $from->setTimezone('America/Los_Angeles')->toDateString());
        $this->assertSame('2026-11-30', $to->setTimezone('America/Los_Angeles')->toDateString());
    }

    public function test_it_counts_calls_texts_people_and_gifts_in_the_period(): void
    {
        $user = User::factory()->create();
        $conversation = Conversation::factory()->for($this->organization)->create();
        $this->incomingCall(['outcome' => 'answered', 'accepted' => true]);
        $this->incomingCall(['outcome' => 'voicemail']);
        $this->incomingCall(['outcome' => 'after_hours']);
        $this->incomingCall(['outcome' => 'donation']);
        Call::create(['organization_id' => $this->organization->id, 'call_sid' => 'CAout', 'direction' => 'outbound', 'outcome' => 'connected', 'to' => '+15105550123']);
        Message::factory()->for($conversation)->create(['organization_id' => $this->organization->id, 'direction' => 'inbound']);
        Message::factory()->for($conversation)->create(['organization_id' => $this->organization->id, 'direction' => 'outbound', 'sent_by_user_id' => $user->id]);
        Message::factory()->for($conversation)->create(['organization_id' => $this->organization->id, 'direction' => 'outbound', 'automation' => 'missed_call']);
        Donation::factory()->for($this->organization)->create(['amount_cents' => 3600, 'source' => 'text']);
        Donation::factory()->for($this->organization)->create(['amount_cents' => 18000, 'source' => 'web']);
        Donation::factory()->for($this->organization)->create(['amount_cents' => 5000, 'status' => 'declined']);
        $old = $this->incomingCall(['outcome' => 'answered', 'accepted' => true]);
        $old->forceFill(['created_at' => now()->subMonths(2)])->save();

        [$from, $to] = ActivityReport::range($this->organization, 'this_week');
        $report = app(ActivityReport::class)->summarize($this->organization, $from, $to);

        $this->assertSame(['incoming' => 4, 'answered' => 1, 'voicemail' => 1, 'unanswered' => 1, 'outgoing' => 1], $report['calls']);
        $this->assertSame(['received' => 1, 'sent_by_staff' => 1, 'automatic' => 1], $report['texts']);
        $this->assertSame(1, $report['new_people']);
        $this->assertSame(2, $report['gifts']['count']);
        $this->assertSame(21600, $report['gifts']['total_cents']);
        $this->assertSame(['text' => 3600, 'web' => 18000], collect($report['gifts']['by_source'])->sortKeys()->all());
    }
}
