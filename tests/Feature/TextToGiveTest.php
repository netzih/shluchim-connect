<?php

namespace Tests\Feature;

use App\Jobs\ChargeTextGift;
use App\Jobs\FollowUpDonation;
use App\Jobs\SendAutomatedText;
use App\Models\Conversation;
use App\Models\Donation;
use App\Models\Organization;
use App\Models\SavedCard;
use App\Services\Donations;
use App\Services\LineSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Twilio\Security\RequestValidator;

class TextToGiveTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->organization = Organization::factory()->create([
            'name' => 'Chabad Test Center',
            'sms_active' => true,
            'sms_outbound_enabled' => true,
            'donations_enabled' => true,
            'payment_processor' => 'stripe',
            'stripe_publishable_key' => 'pk_test_123',
            'stripe_secret_key' => 'sk_test_456',
        ]);
    }

    private function textIn(string $body, string $sid): TestResponse
    {
        $url = route('sms.incoming', ['provider' => 'twilio', 'organization' => $this->organization]);
        $params = ['MessageSid' => $sid, 'From' => '+14155550123', 'To' => '+13415550100', 'Body' => $body, 'NumMedia' => '0'];

        return $this->post($url, $params, ['X-Twilio-Signature' => (new RequestValidator('test-auth-token'))->computeSignature($url, $params)]);
    }

    private function savedCard(): SavedCard
    {
        $conversation = Conversation::forPhone($this->organization, '+14155550123');

        return SavedCard::create([
            'organization_id' => $this->organization->id, 'conversation_id' => $conversation->id, 'processor' => 'stripe',
            'reference' => 'cus_1:pm_1', 'brand' => 'Visa', 'last4' => '4242', 'exp_month' => '04', 'exp_year' => '2030',
            'email' => 'moshe@example.com', 'name' => 'Moshe Cohen',
        ]);
    }

    public function test_give_replies_with_a_link_to_the_donate_page(): void
    {
        $this->textIn('Give', 'SM1')->assertOk();

        $conversation = Conversation::sole();
        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => str_starts_with($job->body, 'Thank you! Give to Chabad Test Center here: ')
            && str_contains($job->body, "d={$conversation->give_token}")
            && str_ends_with($job->body, ' Reply STOP to opt out.'));
        $this->assertSame('Give', $conversation->last_preview);
    }

    public function test_give_with_an_amount_fills_in_the_amount(): void
    {
        $this->textIn('DONATE $36', 'SM1');

        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => str_contains($job->body, 'amount=36'));
    }

    public function test_a_saved_card_is_charged_only_after_the_donor_replies_1(): void
    {
        $this->savedCard();

        $this->textIn('give 36', 'SM1');
        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => $job->body === 'Reply 1 to give $36 to Chabad Test Center with your Visa ending 4242, or 2 to use a different card. Reply STOP to opt out.');
        Queue::assertNotPushed(ChargeTextGift::class);

        $this->textIn('1', 'SM2');
        Queue::assertPushed(ChargeTextGift::class, fn (ChargeTextGift $job): bool => $job->amountCents === 3600);
        $this->assertNull(Conversation::sole()->pending_gift_cents);
    }

    public function test_replying_2_sends_a_link_instead(): void
    {
        $this->savedCard();

        $this->textIn('give 36', 'SM1');
        $this->textIn('2', 'SM2');

        Queue::assertNotPushed(ChargeTextGift::class);
        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => str_starts_with($job->body, 'Give to Chabad Test Center with any card here:'));
    }

    public function test_a_late_1_is_just_a_text(): void
    {
        $this->savedCard();

        $this->textIn('give 36', 'SM1');
        $this->travel(20)->minutes();
        $this->textIn('1', 'SM2');

        Queue::assertNotPushed(ChargeTextGift::class);
    }

    public function test_ordinary_texts_are_left_alone(): void
    {
        $this->textIn('I want to give you a call about the dinner', 'SM1');
        $this->textIn('1', 'SM2');

        Queue::assertNotPushed(SendAutomatedText::class);
    }

    public function test_nothing_happens_when_donations_are_off(): void
    {
        $this->organization->update(['donations_enabled' => false]);

        $this->textIn('GIVE', 'SM1');

        Queue::assertNotPushed(SendAutomatedText::class);
    }

    public function test_confirmed_text_gifts_charge_the_saved_card(): void
    {
        $card = $this->savedCard();
        $this->travelTo(CarbonImmutable::parse('2026-11-25 11:00', 'America/Los_Angeles'));
        Http::fake(['api.stripe.com/v1/payment_intents' => Http::response([
            'id' => 'pi_7', 'status' => 'succeeded', 'payment_method' => ['card' => ['brand' => 'visa', 'last4' => '4242']],
        ])]);

        (new ChargeTextGift($card->conversation, 3600))->handle(app(Donations::class), app(LineSchedule::class));

        $donation = Donation::sole();
        $this->assertSame('succeeded', $donation->status);
        $this->assertSame('text', $donation->source);
        $this->assertSame('moshe@example.com', $donation->donor_email);
        Queue::assertPushed(FollowUpDonation::class);
        Http::assertSent(fn (Request $request): bool => $request['customer'] === 'cus_1' && $request['payment_method'] === 'pm_1' && $request['off_session'] === 'true');
    }

    public function test_text_gifts_wait_for_havdalah(): void
    {
        $card = $this->savedCard();
        $this->travelTo(CarbonImmutable::parse('2026-11-28 12:00', 'America/Los_Angeles'));
        Http::fake();

        (new ChargeTextGift($card->conversation, 3600))->handle(app(Donations::class), app(LineSchedule::class));

        Http::assertNothingSent();
        $this->assertSame(0, Donation::count());
        Queue::assertPushed(ChargeTextGift::class, fn (ChargeTextGift $job): bool => $job->delay !== null);
    }

    public function test_a_declined_saved_card_gets_a_link_to_try_another(): void
    {
        $card = $this->savedCard();
        $this->travelTo(CarbonImmutable::parse('2026-11-25 11:00', 'America/Los_Angeles'));
        Http::fake(['api.stripe.com/*' => Http::response(['error' => ['type' => 'card_error', 'code' => 'card_declined', 'message' => 'Your card was declined.']], 402)]);

        (new ChargeTextGift($card->conversation, 3600))->handle(app(Donations::class), app(LineSchedule::class));

        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => str_starts_with($job->body, 'Your card was declined. You can give with another card here:'));
    }
}
