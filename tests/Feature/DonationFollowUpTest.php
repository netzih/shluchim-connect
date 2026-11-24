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
        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => $job->body === 'Thank you for your $36 gift to Chabad Test Center! Your receipt is on its way by email.');
        Queue::assertPushed(SyncDonationToCrm::class);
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
