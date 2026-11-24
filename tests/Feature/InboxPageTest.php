<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InboxPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_inbox_shell_loads_for_any_app_path(): void
    {
        $this->withoutVite();

        $this->get('/app')->assertOk()->assertSee('id="root"', false)->assertSee('manifest.webmanifest');
        $this->get('/app/c/12')->assertOk();
    }

    public function test_root_redirects_to_the_inbox(): void
    {
        $this->get('/')->assertRedirect('/app');
    }

    public function test_sign_in_with_correct_and_wrong_passwords(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse']);
        Organization::factory()->create()->users()->attach($user, ['role' => 'staff']);

        $this->postJson('/app/session', ['email' => $user->email, 'password' => 'nope'])->assertUnprocessable();
        $this->assertGuest();

        $this->postJson('/app/session', ['email' => $user->email, 'password' => 'correct-horse'])->assertOk();
        $this->assertAuthenticatedAs($user);

        $this->deleteJson('/app/session')->assertOk();
        $this->assertGuest();
    }
}
