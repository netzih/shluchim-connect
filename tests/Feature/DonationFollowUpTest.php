<?php

namespace Tests\Feature;

use App\Crm\ContactMatcher;
use App\Filament\Pages\DonationSettings;
use App\Jobs\FollowUpDonation;
use App\Jobs\SendAutomatedText;
use App\Jobs\SyncDonationToCrm;
use App\Models\Conversation;
use App\Models\Donation;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\DonationReceipt;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class DonationFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create([
            'name' => 'Chabad Test Center',
            'legal_name' => 'Chabad Test Center Inc.',
            'ein' => '12-3456789',
            'sms_active' => true,
            'sms_outbound_enabled' => true,
            'donations_enabled' => true,
            'payment_processor' => 'stripe',
            'stripe_publishable_key' => 'pk_test_123',
            'stripe_secret_key' => 'sk_test_456',
        ]);
        $this->conversation = Conversation::factory()->for($this->organization)->create(['phone' => '+14155550123']);
    }

    private function donation(array $attributes = []): Donation
    {
        return Donation::factory()->for($this->organization)->create([
            'conversation_id' => $this->conversation->id,
            'amount_cents' => 3600,
            'donor_name' => 'Moshe Cohen',
            'donor_email' => 'moshe@example.com',
            ...$attributes,
        ]);
    }

    public function test_the_app_emails_a_tax_receipt_and_texts_thanks(): void
    {
        Queue::fake();
        Notification::fake();
        $donation = $this->donation(['dedication' => 'In honor of Rivka']);

        (new FollowUpDonation($donation))->handle();
        (new FollowUpDonation($donation))->handle();

        Notification::assertSentOnDemandTimes(DonationReceipt::class, 1);
        Notification::assertSentOnDemand(DonationReceipt::class, function (DonationReceipt $receipt, array $channels, AnonymousNotifiable $notifiable): bool {
            $text = implode(' ', $receipt->toMail($notifiable)->introLines);

            return $notifiable->routes['mail'] === ['moshe@example.com' => 'Moshe Cohen']
                && str_contains($text, '$36')
                && str_contains($text, 'In honor of Rivka')
                && str_contains($text, 'No goods or services were provided')
                && str_contains($text, 'EIN: 12-3456789');
        });
        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => $job->body === 'Thank you for your $36 gift to Chabad Test Center! Your receipt is on its way by email. Reply STOP to opt out.');
        Queue::assertNotPushed(SyncDonationToCrm::class);
        $this->assertSame('💝 Donation $36', $this->conversation->fresh()->last_preview);
    }

    public function test_no_app_receipt_when_the_crm_sends_it(): void
    {
        Queue::fake();
        Notification::fake();
        $this->organization->update(['receipt_sender' => 'crm']);

        (new FollowUpDonation($this->donation()))->handle();

        Notification::assertNothingSent();
        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => ! str_contains($job->body, 'receipt'));
    }

    public function test_civicrm_records_a_contribution_and_sends_its_receipt_when_chosen(): void
    {
        $this->organization->update(['crm_driver' => 'civicrm', 'crm_url' => 'https://crm.example.org', 'crm_api_key' => 'secret-key', 'receipt_sender' => 'crm']);
        Http::fake([
            '*/api4/Phone/get' => Http::response(['values' => [['contact_id' => 42, 'contact_id.display_name' => 'Moshe Cohen', 'contact_id.contact_type' => 'Individual']]]),
            '*/api4/Contribution/create' => Http::response(['values' => [['id' => 777]]]),
            '*/civicrm/ajax/rest' => Http::response(['is_error' => 0]),
            '*/api4/ReceiptLink/get' => Http::response(['values' => []]),
        ]);
        $donation = $this->donation(['charge_id' => 'pi_9']);

        (new SyncDonationToCrm($donation))->handle(app(ContactMatcher::class));

        $this->assertSame('777', $donation->fresh()->crm_activity_id);
        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), 'Contribution/create')) {
                return false;
            }
            $values = json_decode($request['params'], true)['values'];

            return $values['contact_id'] === 42 && $values['total_amount'] === '36.00' && $values['contribution_status_id:name'] === 'Pending';
        });
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/civicrm/ajax/rest')
            && $request['action'] === 'completetransaction'
            && json_decode($request['json'], true) === ['id' => 777, 'trxn_id' => 'pi_9', 'is_email_receipt' => 1, 'receive_date' => $donation->created_at->setTimezone('America/Los_Angeles')->format('Y-m-d H:i:s')]);
    }

    public function test_the_thank_you_text_links_to_the_civicrm_receipt(): void
    {
        Queue::fake();
        Notification::fake();
        $this->useCiviCrm();
        Http::fake([
            '*/api4/Phone/get' => Http::response(['values' => [['contact_id' => 42, 'contact_id.display_name' => 'Moshe Cohen', 'contact_id.contact_type' => 'Individual']]]),
            '*/api4/Contribution/create' => Http::response(['values' => [['id' => 777]]]),
            '*/api4/ReceiptLink/get' => Http::response(['values' => [['contribution_id' => 777, 'url' => 'https://crm.example.org/civicrm/receipt/?id=777&cs=0123456789abcdef']]]),
        ]);
        $donation = $this->donation(['source' => 'phone', 'donor_email' => null]);

        (new FollowUpDonation($donation))->handle();

        $this->assertSame('777', $donation->fresh()->crm_activity_id);
        $this->assertSame('https://crm.example.org/civicrm/receipt/?id=777&cs=0123456789abcdef', $donation->fresh()->receipt_url);
        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => $job->body === 'Thank you for your $36 gift to Chabad Test Center! Your receipt: https://crm.example.org/civicrm/receipt/?id=777&cs=0123456789abcdef Reply STOP to opt out.');
        Queue::assertNotPushed(SyncDonationToCrm::class);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'ReceiptLink/get')
            && json_decode($request['params'], true)['where'] === [['contribution_id', '=', 777]]);
    }

    public function test_an_unknown_caller_is_added_to_civicrm_by_number_so_the_gift_has_a_receipt(): void
    {
        Queue::fake();
        $this->useCiviCrm();
        $this->conversation->update(['contact_name' => null]);
        Http::fake([
            '*/api4/Phone/get' => Http::response(['values' => []]),
            '*/api4/Contact/create' => Http::response(['values' => [['id' => 88]]]),
            '*/api4/Contribution/create' => Http::response(['values' => [['id' => 778]]]),
            '*/api4/ReceiptLink/get' => Http::response(['values' => [['contribution_id' => 778, 'url' => 'https://crm.example.org/civicrm/receipt/?id=778&cs=fedcba9876543210', 'needs_name' => true]]]),
        ]);
        $donation = $this->donation(['source' => 'phone', 'donor_name' => null, 'donor_email' => null]);

        (new FollowUpDonation($donation))->handle();

        $this->assertSame('matched', $this->conversation->fresh()->crm_match_status);
        $this->assertSame('88', $this->conversation->fresh()->crm_contact_id);
        $this->assertSame('778', $donation->fresh()->crm_activity_id);
        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), 'Contact/create')) {
                return false;
            }
            $params = json_decode($request['params'], true);

            return $params['values']['first_name'] === '' && $params['values']['last_name'] === ''
                && $params['values']['display_name'] === '(415) 555-0123'
                && $params['values']['sort_name'] === '(415) 555-0123'
                && $params['chain']['phone'][2]['values']['phone'] === '(415) 555-0123'
                && ! isset($params['chain']['email']);
        });
        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => $job->body === 'Thank you for your $36 gift to Chabad Test Center! Add your name for your receipt: https://crm.example.org/civicrm/receipt/?id=778&cs=fedcba9876543210 Reply STOP to opt out.');
    }

    public function test_without_the_receipt_links_extension_the_text_has_no_link(): void
    {
        Queue::fake();
        $this->useCiviCrm();
        Http::fake([
            '*/api4/Phone/get' => Http::response(['values' => [['contact_id' => 42, 'contact_id.display_name' => 'Moshe Cohen', 'contact_id.contact_type' => 'Individual']]]),
            '*/api4/Contribution/create' => Http::response(['values' => [['id' => 777]]]),
            '*/api4/ReceiptLink/get' => Http::response(['error_code' => 0, 'error_message' => 'API (ReceiptLink, get) does not exist'], 500),
        ]);
        $donation = $this->donation();

        (new FollowUpDonation($donation))->handle();

        $this->assertSame('777', $donation->fresh()->crm_activity_id);
        $this->assertNull($donation->fresh()->receipt_url);
        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => $job->body === 'Thank you for your $36 gift to Chabad Test Center! Your receipt is on its way by email. Reply STOP to opt out.');
    }

    public function test_when_the_crm_is_down_the_thanks_go_out_and_the_gift_syncs_later(): void
    {
        Queue::fake();
        $this->useCiviCrm();
        Http::fake(['*/api4/Phone/get' => Http::response('Bad gateway', 502)]);
        $donation = $this->donation(['donor_email' => null]);

        (new FollowUpDonation($donation))->handle();

        $this->assertNull($donation->fresh()->crm_activity_id);
        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => $job->body === 'Thank you for your $36 gift to Chabad Test Center! Reply STOP to opt out.');
        Queue::assertPushed(SyncDonationToCrm::class);
    }

    public function test_a_retry_fetches_the_receipt_link_without_logging_the_gift_again(): void
    {
        $this->useCiviCrm();
        Http::fake([
            '*/api4/ReceiptLink/get' => Http::response(['values' => [['contribution_id' => 777, 'url' => 'https://crm.example.org/civicrm/receipt/?id=777&cs=0123456789abcdef']]]),
        ]);
        $donation = $this->donation(['crm_activity_id' => '777']);

        (new SyncDonationToCrm($donation))->handle(app(ContactMatcher::class));

        $this->assertSame('https://crm.example.org/civicrm/receipt/?id=777&cs=0123456789abcdef', $donation->fresh()->receipt_url);
        Http::assertSentCount(1);
    }

    private function useCiviCrm(): void
    {
        $this->organization->update(['crm_driver' => 'civicrm', 'crm_url' => 'https://crm.example.org', 'crm_api_key' => 'secret-key']);
    }

    public function test_settings_check_the_processor_before_saving(): void
    {
        $owner = User::factory()->create();
        $this->organization->users()->attach($owner, ['role' => 'owner']);
        $this->organization->update(['payment_processor' => null, 'stripe_secret_key' => null, 'stripe_publishable_key' => null, 'donations_enabled' => false, 'ein' => null]);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->organization);
        Filament::bootCurrentPanel();

        Http::fake([
            'api.stripe.com/v1/balance' => Http::sequence()
                ->push(['error' => ['message' => 'Invalid API Key provided']], 401)
                ->push(['object' => 'balance']),
            'api.stripe.com/v1/payment_method_domains' => Http::response(['id' => 'pmd_1', 'domain_name' => 'localhost']),
        ]);
        Livewire::test(DonationSettings::class)
            ->fillForm(['donations_enabled' => true, 'payment_processor' => 'stripe', 'stripe_publishable_key' => 'pk_test_1', 'stripe_secret_key' => 'sk_test_bad', 'receipt_sender' => 'app'])
            ->call('save');
        $this->assertNull($this->organization->fresh()->stripe_secret_key);

        Livewire::test(DonationSettings::class)
            ->fillForm(['donations_enabled' => true, 'payment_processor' => 'stripe', 'stripe_publishable_key' => 'pk_test_1', 'stripe_secret_key' => 'sk_test_good', 'receipt_sender' => 'app', 'donation_amounts' => '18, 36, 100', 'ein' => '123456789'])
            ->call('save')
            ->assertHasNoErrors();

        $organization = $this->organization->fresh();
        $this->assertTrue($organization->takesDonations());
        $this->assertSame('sk_test_good', $organization->stripe_secret_key);
        $this->assertSame([18, 36, 100], $organization->donation_amounts);
        $this->assertSame('12-3456789', $organization->ein);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/payment_method_domains')
            && $request['domain_name'] === parse_url(config('app.url'), PHP_URL_HOST));
    }
}
