<?php

namespace Tests\Feature;

use App\Models\SignupRequest;
use App\Notifications\SignupRequested;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LandingPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['services.connect.signup_email' => 'team@example.org']);
    }

    public function test_the_home_page_explains_connect_and_links_to_sign_in(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Every call to your Chabad house, answered.')
            ->assertSee('href="/app"', false)
            ->assertSee(route('signup.store'), false);
    }

    public function test_a_sign_up_is_saved_and_emailed(): void
    {
        $this->post(route('signup.store'), [
            'name' => 'Rabbi Mendel',
            'chabad_house' => 'Chabad of Riverside',
            'city' => 'Riverside',
            'phone' => '555-555-0110',
            'email' => 'mendel@example.org',
        ])->assertRedirect(route('home').'#start')->assertSessionHas('signup', 'sent');

        $signup = SignupRequest::sole();
        $this->assertSame('Chabad of Riverside', $signup->chabad_house);
        $this->assertSame('+15555550110', $signup->phone);

        Notification::assertSentTo(
            new AnonymousNotifiable,
            SignupRequested::class,
            fn (SignupRequested $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'team@example.org'
                && $notification->signup->is($signup),
        );
    }

    public function test_the_thank_you_replaces_the_form_after_sending(): void
    {
        $this->withSession(['signup' => 'sent'])->get('/')
            ->assertSee('We got your details')
            ->assertDontSee('name="chabad_house"', false);
    }

    public function test_a_sign_up_needs_a_name_a_chabad_house_and_an_email(): void
    {
        $this->post(route('signup.store'), ['email' => 'not-an-email'])
            ->assertSessionHasErrors(['name', 'chabad_house', 'email']);

        $this->assertDatabaseCount('signup_requests', 0);
        Notification::assertNothingSent();
    }

    public function test_bots_that_fill_the_hidden_field_are_thanked_but_ignored(): void
    {
        $this->post(route('signup.store'), [
            'name' => 'Spam',
            'chabad_house' => 'Spam',
            'email' => 'spam@example.org',
            'website' => 'https://spam.example',
        ])->assertRedirect(route('home').'#start');

        $this->assertDatabaseCount('signup_requests', 0);
        Notification::assertNothingSent();
    }

    public function test_sign_ups_are_kept_even_without_an_address_to_email(): void
    {
        config(['services.connect.signup_email' => null]);

        $this->post(route('signup.store'), [
            'name' => 'Rabbi Mendel',
            'chabad_house' => 'Chabad of Riverside',
            'email' => 'mendel@example.org',
        ])->assertSessionHas('signup', 'sent');

        $this->assertDatabaseCount('signup_requests', 1);
        Notification::assertNothingSent();
    }
}
