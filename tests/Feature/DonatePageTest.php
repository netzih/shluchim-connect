<?php

namespace Tests\Feature;

use App\Jobs\FollowUpDonation;
use App\Models\Conversation;
use App\Models\Donation;
use App\Models\Organization;
use App\Models\SavedCard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DonatePageTest extends TestCase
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
            'donations_enabled' => true,
            'payment_processor' => 'stripe',
            'stripe_publishable_key' => 'pk_test_123',
            'stripe_secret_key' => 'sk_test_456',
        ]);
    }

    private function give(array $fields = []): TestResponse
    {
        return $this->postJson(route('give.store', ['organization' => $this->organization->slug]), [
            'amount' => 36,
            'name' => 'Moshe Cohen',
            'email' => 'moshe@example.com',
            'token' => 'pm_card_visa',
            'processor' => $this->organization->payment_processor,
            ...$fields,
        ]);
    }

    private function stripeSucceeds(): void
    {
        Http::fake([
            'api.stripe.com/v1/customers' => Http::response(['id' => 'cus_1']),
            'api.stripe.com/v1/payment_intents' => Http::response([
                'id' => 'pi_1',
                'status' => 'succeeded',
                'payment_method' => ['id' => 'pm_card_visa', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 4, 'exp_year' => 2030]],
            ]),
        ]);
    }

    public function test_the_donate_page_is_hidden_until_donations_are_on(): void
    {
        $this->organization->update(['donations_enabled' => false]);

        $this->get(route('give.show', ['organization' => $this->organization->slug]))->assertNotFound();
    }

    public function test_the_donate_page_shows_suggested_amounts_and_locks_down_scripts(): void
    {
        $this->organization->update(['donation_amounts' => [18, 54]]);

        $this->get(route('give.show', ['organization' => $this->organization->slug, 'amount' => 54]))
            ->assertOk()
            ->assertSee('Chabad Test Center')
            ->assertSee('$18')
            ->assertSee('$54')
            ->assertSee('pk_test_123')
            ->assertDontSee('sk_test_456')
            ->assertHeader('Content-Security-Policy');
    }

    public function test_a_card_gift_is_charged_once_and_followed_up(): void
    {
        $this->stripeSucceeds();

        $this->give(['dedication' => 'In memory of Sarah bas Avraham'])
            ->assertOk()
            ->assertJsonPath('status', 'succeeded')
            ->assertJsonPath('message', 'Thank you! Your gift of $36 to Chabad Test Center went through. A receipt is on its way to your email.');

        $donation = Donation::sole();
        $this->assertSame('succeeded', $donation->status);
        $this->assertSame(3600, $donation->amount_cents);
        $this->assertSame('pi_1', $donation->charge_id);
        $this->assertSame('4242', $donation->card_last4);
        $this->assertSame('web', $donation->source);
        Queue::assertPushed(FollowUpDonation::class);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/payment_intents')
            && $request['amount'] === 3600
            && $request['payment_method'] === 'pm_card_visa'
            && $request->header('Idempotency-Key')[0] === $donation->reference);
    }

    public function test_the_save_card_offer_discloses_rates_and_how_to_opt_out(): void
    {
        $this->withoutVite();
        $conversation = Conversation::factory()->for($this->organization)->create(['phone' => '+14155550123']);

        $this->get($conversation->giveUrl())
            ->assertOk()
            ->assertSee('from my phone ending 0123.', false)
            ->assertSee('Msg &amp; data rates may apply. Reply STOP to opt out.', false);
    }

    public function test_a_donor_who_came_from_a_text_can_save_their_card(): void
    {
        $this->stripeSucceeds();
        $conversation = Conversation::factory()->for($this->organization)->create(['phone' => '+14155550123']);
        $token = str($conversation->giveUrl())->after('d=')->before('&')->toString();

        $this->give(['save_card' => true, 'd' => $token])->assertOk();

        $card = SavedCard::sole();
        $this->assertSame($conversation->id, $card->conversation_id);
        $this->assertSame('cus_1:pm_card_visa', $card->reference);
        $this->assertSame('4242', $card->last4);
        $this->assertSame($conversation->id, Donation::sole()->conversation_id);
    }

    public function test_apple_pay_and_google_pay_gifts_are_never_saved(): void
    {
        $this->stripeSucceeds();
        $conversation = Conversation::factory()->for($this->organization)->create();
        $token = str($conversation->giveUrl())->after('d=')->toString();

        $this->give(['save_card' => true, 'wallet' => true, 'd' => $token])->assertOk();

        $this->assertSame(0, SavedCard::count());
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/customers'));
    }

    public function test_cards_are_not_saved_from_an_expired_link(): void
    {
        $this->stripeSucceeds();
        $conversation = Conversation::factory()->for($this->organization)->create();
        $token = str($conversation->giveUrl())->after('d=')->toString();
        $this->travel(Conversation::GIVE_LINK_DAYS + 1)->days();

        $this->give(['save_card' => true, 'd' => $token])->assertOk();

        $this->assertSame(0, SavedCard::count());
        $this->assertNull(Donation::sole()->conversation_id);
    }

    public function test_a_declined_card_tells_the_donor_why(): void
    {
        Http::fake(['api.stripe.com/*' => Http::response(['error' => ['type' => 'card_error', 'code' => 'card_declined', 'message' => 'Your card has insufficient funds.']], 402)]);

        $this->give()
            ->assertStatus(402)
            ->assertJsonPath('message', 'Your card has insufficient funds.');

        $this->assertSame('declined', Donation::sole()->status);
        Queue::assertNotPushed(FollowUpDonation::class);
    }

    public function test_no_answer_from_the_processor_is_not_treated_as_a_decline(): void
    {
        Http::fake(['api.stripe.com/*' => Http::response(['error' => ['message' => 'Server error']], 500)]);

        $this->give()
            ->assertStatus(202)
            ->assertJsonPath('status', 'unknown');

        $this->assertSame('unknown', Donation::sole()->status);
    }

    public function test_payarc_gifts_charge_the_hosted_fields_token(): void
    {
        $this->organization->update(['payment_processor' => 'payarc', 'payarc_client_id' => 'client-123', 'payarc_bearer_token' => 'bearer-456', 'payarc_sandbox' => true]);
        Http::fake(['testapi.payarc.net/v1/charges' => Http::response(['data' => [
            'object' => 'Charge', 'id' => 'CH1', 'amount' => 3600, 'amount_approved' => 3600, 'status' => 'submitted_for_settlement',
            'failure_code' => null, 'failure_message' => null, 'card' => ['data' => ['object' => 'Card', 'brand' => 'V', 'last4digit' => '5439']],
        ]])]);

        $this->give(['token' => 'tok-abc'])->assertOk()->assertJsonPath('status', 'succeeded');

        $donation = Donation::sole();
        $this->assertSame('CH1', $donation->charge_id);
        $this->assertSame('Visa', $donation->card_brand);
        Http::assertSent(fn (Request $request): bool => $request['token_id'] === 'tok-abc'
            && $request['amount'] === 3600
            && $request['do_not_send_email_to_customer'] === 'yes'
            && $request->header('Authorization')[0] === 'Bearer bearer-456');
    }

    public function test_payarc_declines_use_the_donor_wording(): void
    {
        $this->organization->update(['payment_processor' => 'payarc', 'payarc_client_id' => 'client-123', 'payarc_bearer_token' => 'bearer-456']);
        Http::fake(['api.payarc.net/v1/charges' => Http::response(['data' => [
            'object' => 'Charge', 'id' => 'CH2', 'amount' => 3600, 'status' => 'failed', 'failure_code' => 'D2005', 'failure_message' => 'Do Not Honor',
        ]])]);

        $this->give(['token' => 'tok-abc'])->assertStatus(402);

        $this->assertSame('declined', Donation::sole()->status);
    }

    public function test_amounts_must_be_reasonable(): void
    {
        $this->give(['amount' => 0.5])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->give(['amount' => 1_000_000])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->assertSame(0, Donation::count());
    }
}
