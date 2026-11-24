<?php

namespace Tests\Feature;

use App\Filament\Resources\RecurringGifts\Pages\ListRecurringGifts;
use App\Jobs\FollowUpDonation;
use App\Jobs\MonthlyGiftDeclined;
use App\Jobs\SendAutomatedText;
use App\Models\Donation;
use App\Models\Organization;
use App\Models\RecurringGift;
use App\Models\SavedCard;
use App\Models\User;
use App\Notifications\DonationReceipt;
use App\Notifications\MonthlyGiftStarted;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class MonthlyGiftsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00', 'America/Los_Angeles')); // a Wednesday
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

    private function stripeSucceeds(): void
    {
        Http::fake([
            'api.stripe.com/v1/customers' => Http::response(['id' => 'cus_1']),
            'api.stripe.com/v1/payment_intents' => Http::response(['id' => 'pi_1', 'status' => 'succeeded', 'payment_method' => ['card' => ['brand' => 'visa', 'last4' => '4242']]]),
            'api.stripe.com/v1/setup_intents' => Http::response(['id' => 'seti_1', 'status' => 'succeeded', 'payment_method' => ['card' => ['brand' => 'mastercard', 'last4' => '4444', 'exp_month' => 1, 'exp_year' => 2031]]]),
        ]);
    }

    private function giftDueToday(array $attributes = []): RecurringGift
    {
        $card = SavedCard::create([
            'organization_id' => $this->organization->id, 'processor' => 'stripe', 'reference' => 'cus_1:pm_1',
            'brand' => 'Visa', 'last4' => '4242', 'email' => 'moshe@example.com', 'name' => 'Moshe Cohen',
        ]);

        return RecurringGift::factory()->for($this->organization)->create([
            'saved_card_id' => $card->id, 'day_of_month' => 18, 'next_charge_on' => '2026-11-18', 'donor_name' => 'Moshe Cohen', 'donor_email' => 'moshe@example.com',
            ...$attributes,
        ]);
    }

    public function test_a_monthly_gift_charges_today_saves_the_card_and_schedules_next_month(): void
    {
        $this->stripeSucceeds();

        $this->postJson(route('give.store', ['organization' => $this->organization->slug]), [
            'amount' => 18, 'name' => 'Moshe Cohen', 'email' => 'moshe@example.com', 'token' => 'pm_card_visa',
            'processor' => 'stripe', 'frequency' => 'monthly', 'dedication' => 'For the building fund',
        ])->assertOk()->assertJsonPath('status', 'succeeded');

        $gift = RecurringGift::sole();
        $this->assertSame(1800, $gift->amount_cents);
        $this->assertSame(18, $gift->day_of_month);
        $this->assertSame('2026-12-18', $gift->next_charge_on->toDateString());
        $this->assertSame('For the building fund', $gift->dedication);
        $this->assertSame('cus_1:pm_card_visa', $gift->savedCard->reference);
        $this->assertNull($gift->savedCard->conversation_id);
        $this->assertSame($gift->id, Donation::sole()->recurring_gift_id);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/payment_intents') && $request['setup_future_usage'] === 'off_session');
    }

    public function test_wallets_cannot_start_a_monthly_gift(): void
    {
        $this->postJson(route('give.store', ['organization' => $this->organization->slug]), [
            'amount' => 18, 'name' => 'Moshe', 'email' => 'moshe@example.com', 'token' => 'pm_1', 'processor' => 'stripe', 'frequency' => 'monthly', 'wallet' => true,
        ])->assertUnprocessable();

        $this->assertSame(0, RecurringGift::count());
    }

    public function test_due_gifts_are_charged_once_and_moved_to_next_month(): void
    {
        $this->stripeSucceeds();
        $gift = $this->giftDueToday();

        $this->artisan('donations:charge-monthly')->assertSuccessful();
        $this->artisan('donations:charge-monthly')->assertSuccessful();

        $donation = Donation::sole();
        $this->assertSame('monthly', $donation->source);
        $this->assertSame('succeeded', $donation->status);
        $this->assertSame($gift->id, $donation->recurring_gift_id);
        $this->assertSame('2026-12-18', $gift->fresh()->next_charge_on->toDateString());
        Http::assertSent(fn (Request $request): bool => $request['customer'] === 'cus_1' && $request['off_session'] === 'true');
    }

    public function test_gifts_due_on_shabbos_wait_until_after_havdalah(): void
    {
        $this->stripeSucceeds();
        $this->travelTo(CarbonImmutable::parse('2026-11-21 12:00', 'America/Los_Angeles')); // Shabbos
        $this->giftDueToday(['next_charge_on' => '2026-11-21', 'day_of_month' => 21]);

        $this->artisan('donations:charge-monthly');
        $this->assertSame(0, Donation::count());

        $this->travelTo(CarbonImmutable::parse('2026-11-21 19:00', 'America/Los_Angeles'));
        $this->artisan('donations:charge-monthly');
        $this->assertSame(1, Donation::count());
    }

    public function test_declines_are_retried_then_the_gift_pauses(): void
    {
        Http::fake(['api.stripe.com/*' => Http::response(['error' => ['type' => 'card_error', 'code' => 'card_declined', 'message' => 'Your card was declined.']], 402)]);
        $gift = $this->giftDueToday();

        $this->artisan('donations:charge-monthly');
        $this->assertSame(1, $gift->fresh()->failed_attempts);
        $this->assertSame('2026-11-21', $gift->fresh()->next_charge_on->toDateString());
        Queue::assertPushed(MonthlyGiftDeclined::class);

        $this->travelTo(CarbonImmutable::parse('2026-11-22 10:00', 'America/Los_Angeles'));
        $this->artisan('donations:charge-monthly');
        $this->travelTo(CarbonImmutable::parse('2026-11-25 10:00', 'America/Los_Angeles'));
        $this->artisan('donations:charge-monthly');

        $this->assertSame('paused', $gift->fresh()->status);
        $this->assertSame(3, Donation::where('status', 'declined')->count());
    }

    public function test_the_donor_can_put_a_new_card_on_a_paused_gift(): void
    {
        $this->stripeSucceeds();
        $gift = $this->giftDueToday(['status' => 'paused', 'next_charge_on' => '2026-11-01']);

        $this->get($gift->manageUrl())->assertOk()->assertSee('$36 a month')->assertSee('Paused');

        $this->postJson(route('give.monthly.card', ['organization' => $this->organization->slug, 'token' => $gift->manage_token]), ['token' => 'pm_new'])
            ->assertOk()
            ->assertJsonPath('message', 'Thank you! Your monthly gift will use Mastercard ending 4444 from now on.');

        $gift->refresh();
        $this->assertSame('active', $gift->status);
        $this->assertSame('2026-11-18', $gift->next_charge_on->toDateString());
        $this->assertSame('cus_1:pm_new', $gift->savedCard->reference);
    }

    public function test_the_donor_can_cancel(): void
    {
        $gift = $this->giftDueToday();

        $this->postJson(route('give.monthly.cancel', ['organization' => $this->organization->slug, 'token' => $gift->manage_token]))->assertOk();

        $this->assertSame('cancelled', $gift->fresh()->status);
        $this->artisan('donations:charge-monthly');
        $this->assertSame(0, Donation::count());
    }

    public function test_a_wrong_link_finds_nothing(): void
    {
        $this->giftDueToday();

        $this->get(route('give.monthly', ['organization' => $this->organization->slug, 'token' => 'not-a-real-token']))->assertNotFound();
    }

    public function test_monthly_charges_email_a_receipt_with_the_manage_link_but_send_no_text(): void
    {
        Notification::fake();
        $gift = $this->giftDueToday();
        $donation = Donation::factory()->for($this->organization)->create(['recurring_gift_id' => $gift->id, 'source' => 'monthly', 'donor_email' => 'moshe@example.com']);

        (new FollowUpDonation($donation))->handle();

        Queue::assertNotPushed(SendAutomatedText::class);
        Notification::assertSentOnDemand(DonationReceipt::class, fn (DonationReceipt $receipt, array $channels, AnonymousNotifiable $notifiable): bool => $receipt->toMail($notifiable)->actionUrl === $gift->manageUrl());
    }

    public function test_with_crm_receipts_new_monthly_donors_still_get_their_link(): void
    {
        Notification::fake();
        $this->organization->update(['receipt_sender' => 'crm']);
        $gift = $this->giftDueToday();
        $donation = Donation::factory()->for($this->organization)->create(['recurring_gift_id' => $gift->id, 'source' => 'web', 'donor_email' => 'moshe@example.com']);

        (new FollowUpDonation($donation))->handle();

        Notification::assertNotSentTo(new AnonymousNotifiable, DonationReceipt::class);
        Notification::assertSentOnDemand(MonthlyGiftStarted::class);
    }

    public function test_admins_see_monthly_gifts_and_can_cancel_one(): void
    {
        $owner = User::factory()->create();
        $this->organization->users()->attach($owner, ['role' => 'owner']);
        $gift = $this->giftDueToday();
        $other = RecurringGift::factory()->create();
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->organization);
        Filament::bootCurrentPanel();

        Livewire::test(ListRecurringGifts::class)
            ->assertCountTableRecords(1)
            ->assertCanSeeTableRecords([$gift])
            ->assertCanNotSeeTableRecords([$other])
            ->callAction(TestAction::make('cancel')->table($gift));

        $this->assertSame('cancelled', $gift->fresh()->status);
    }
}
