<?php

namespace Tests\Feature;

use App\Jobs\FollowUpDonation;
use App\Jobs\SendAutomatedText;
use App\Jobs\SyncDonationToCrm;
use App\Models\Call;
use App\Models\Donation;
use App\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Twilio\Security\RequestValidator;

class DonateByPhoneTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-25 11:00', 'America/Los_Angeles')); // Wednesday, office hours
        $this->organization = Organization::factory()->create([
            'name' => 'Chabad Test Center',
            'sms_active' => true,
            'sms_outbound_enabled' => true,
            'donations_enabled' => true,
            'payment_processor' => 'stripe',
            'stripe_publishable_key' => 'pk_test_123',
            'stripe_secret_key' => 'sk_test_456',
            'donate_digit' => 5,
            'phone_pay_connector' => 'Stripe_Connector',
        ]);
    }

    /**
     * @param  array<string, string>  $params
     * @param  array<string, mixed>  $query
     */
    private function callStep(string $route, array $params = [], array $query = []): TestResponse
    {
        $url = route($route, ['provider' => 'twilio', 'organization' => $this->organization, ...$query]);
        $params = ['CallSid' => 'CA123', 'From' => '+14155550123', 'To' => '+13415550100', ...$params];

        return $this->post($url, $params, ['X-Twilio-Signature' => (new RequestValidator('test-auth-token'))->computeSignature($url, $params)]);
    }

    public function test_the_menu_offers_donations_and_the_key_opens_them(): void
    {
        $this->callStep('voice.incoming')->assertSee('To make a donation, press 5.');

        $this->callStep('voice.menu', ['Digits' => '5'])
            ->assertSee(route('donate.start', ['provider' => 'twilio', 'organization' => $this->organization]), false);

        $this->callStep('donate.start')
            ->assertSee('To receive a secure donation link by text message, press 1. Message and data rates may apply.')
            ->assertSee('To give now with a credit card, press 2.');
    }

    public function test_the_donation_option_is_not_offered_when_donations_are_off(): void
    {
        $this->organization->update(['donations_enabled' => false]);

        $this->callStep('voice.incoming')->assertDontSee('donation');
    }

    public function test_the_donation_option_is_left_out_when_callers_could_neither_get_a_text_nor_enter_a_card(): void
    {
        $this->organization->update(['sms_outbound_enabled' => false, 'phone_pay_connector' => null]);

        $this->callStep('voice.incoming')->assertDontSee('donation');
        $this->callStep('voice.menu', ['Digits' => '5'])->assertSee('Sorry, that is not a valid option.');
    }

    public function test_a_caller_who_cannot_get_texts_and_has_no_card_option_is_sent_back_to_the_menu(): void
    {
        $this->organization->update(['phone_pay_connector' => null]);

        $this->callStep('donate.start', ['From' => 'anonymous'])
            ->assertSee('Sorry, we cannot take a donation on this call.')
            ->assertSee(route('voice.incoming', ['provider' => 'twilio', 'organization' => $this->organization]), false)
            ->assertDontSee('<Gather', false);
    }

    public function test_after_hours_callers_are_offered_donations_and_the_key_opens_them(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-25 19:30', 'America/Los_Angeles'));

        $this->callStep('voice.incoming')
            ->assertSee('Our office is currently closed.')
            ->assertSee('To make a donation, press 5.')
            ->assertSee('Otherwise, stay on the line to leave a message.')
            ->assertSee('/voice/after-hours-key', false);

        $this->callStep('voice.after-hours-key', ['Digits' => '5'])
            ->assertSee(route('donate.start', ['provider' => 'twilio', 'organization' => $this->organization]), false);
        $this->callStep('voice.after-hours-key', ['Digits' => '1'])->assertSee('/voice/voicemail', false);
    }

    public function test_after_hours_the_donation_and_emergency_keys_are_both_offered(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-25 19:30', 'America/Los_Angeles'));
        $this->organization->update(['emergency_enabled' => true, 'emergency_phone' => '+15105550999', 'emergency_digit' => 9]);

        $this->callStep('voice.incoming')
            ->assertSee('To make a donation, press 5.')
            ->assertSee('If this is an emergency, press 9.');

        $this->callStep('voice.after-hours-key', ['Digits' => '5'])->assertSee('/donate/start', false)->assertDontSee('<Dial', false);
        $this->callStep('voice.after-hours-key', ['Digits' => '9'])->assertSee('+15105550999');
    }

    public function test_donations_are_not_offered_on_shabbos(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-28 11:00', 'America/Los_Angeles'));

        $this->callStep('voice.incoming')->assertDontSee('donation')->assertSee('<Hangup/>', false);
    }

    public function test_pressing_1_texts_the_caller_a_link(): void
    {
        $this->callStep('donate.choice', ['Digits' => '1'])
            ->assertSee('We have sent a donation link to your phone.')
            ->assertSee('<Hangup/>', false);

        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => $job->conversation->phone === '+14155550123'
            && str_contains($job->body, '/give/'.$this->organization->slug.'?d=')
            && str_ends_with($job->body, 'Reply STOP to opt out.'));
    }

    public function test_card_entry_needs_a_twilio_pay_connector(): void
    {
        $this->organization->update(['phone_pay_connector' => null]);

        $this->callStep('donate.start')->assertDontSee('press 2');
        $this->callStep('donate.choice', ['Digits' => '2'])->assertDontSee('<Pay', false);
    }

    public function test_the_caller_keys_an_amount_confirms_it_and_pays_through_the_connector(): void
    {
        $this->callStep('donate.choice', ['Digits' => '2'])->assertSee('Please enter the amount of your donation in whole dollars');
        $this->callStep('donate.amount', ['Digits' => '36'])->assertSee('You entered 36 dollars.');
        $this->callStep('donate.amount', ['Digits' => '0'])->assertSee('Sorry, that amount is not valid.');

        $this->callStep('donate.confirm', ['Digits' => '1'], ['dollars' => 36])
            ->assertSee('<Pay', false)
            ->assertSee('paymentConnector="Stripe_Connector"', false)
            ->assertSee('chargeAmount="36.00"', false);
    }

    public function test_a_successful_phone_payment_is_recorded_once_and_followed_up(): void
    {
        Call::create(['organization_id' => $this->organization->id, 'call_sid' => 'CA123', 'from' => '+14155550123']);
        $params = ['Result' => 'success', 'PaymentConfirmationCode' => 'ch_99', 'PaymentCardType' => 'visa', 'PaymentCardNumber' => 'xxxxxxxxxxxx4242'];

        $this->callStep('donate.paid', $params, ['dollars' => 36])->assertSee('Your donation of 36 dollars was received.');
        $this->callStep('donate.paid', $params, ['dollars' => 36]);

        $donation = Donation::sole();
        $this->assertSame(3600, $donation->amount_cents);
        $this->assertSame('phone', $donation->source);
        $this->assertSame('4242', $donation->card_last4);
        $this->assertSame('+14155550123', $donation->conversation->phone);
        $this->assertSame('donation', Call::sole()->outcome);
        Queue::assertPushedTimes(FollowUpDonation::class, 1);
    }

    /**
     * PayArc has no Twilio Pay Connector yet. This runs a whole call as if it had one (a Generic Pay Connector
     * named "PayArc_Connector"), to show the app needs nothing from PayArc's API: the connector charges the card.
     */
    public function test_a_payarc_organization_takes_a_card_by_phone_through_its_connector(): void
    {
        Http::preventStrayRequests();
        $this->organization->update([
            'payment_processor' => 'payarc',
            'payarc_client_id' => 'client-123',
            'payarc_bearer_token' => 'bearer-456',
            'payarc_sandbox' => true,
            'phone_pay_connector' => 'PayArc_Connector',
        ]);
        Call::create(['organization_id' => $this->organization->id, 'call_sid' => 'CA123', 'from' => '+14155550123']);

        $this->callStep('donate.start')->assertSee('To give now with a credit card, press 2.');
        $this->callStep('donate.choice', ['Digits' => '2'])->assertSee('Please enter the amount of your donation in whole dollars');
        $this->callStep('donate.amount', ['Digits' => '18#'])->assertSee('You entered 18 dollars.');
        $this->callStep('donate.confirm', ['Digits' => '1'], ['dollars' => 18])
            ->assertSee('paymentConnector="PayArc_Connector"', false)
            ->assertSee('chargeAmount="18.00"', false);

        $this->callStep('donate.paid', [
            'Result' => 'success',
            'PaymentConfirmationCode' => 'payarc_ch_777',
            'PaymentCardType' => 'mastercard',
            'PaymentCardNumber' => 'xxxxxxxxxxxx4444',
        ], ['dollars' => 18])->assertSee('Your donation of 18 dollars was received.');

        $donation = Donation::sole();
        $this->assertSame(1800, $donation->amount_cents);
        $this->assertSame('payarc_ch_777', $donation->charge_id);
        $this->assertSame('twilio-pay:PayArc_Connector', $donation->processor);
        $this->assertSame('Mastercard', $donation->card_brand);
        $this->assertSame('4444', $donation->card_last4);

        (new FollowUpDonation($donation))->handle();

        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => $job->body === 'Thank you for your $18 gift to Chabad Test Center!');
        Queue::assertPushed(SyncDonationToCrm::class);
    }

    public function test_a_failed_phone_payment_charges_nothing(): void
    {
        $this->callStep('donate.paid', ['Result' => 'too-many-failed-attempts'], ['dollars' => 36])
            ->assertSee('your card was not charged');

        $this->assertSame(0, Donation::count());
    }
}
