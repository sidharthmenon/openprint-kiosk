<?php

namespace Tests\Feature;

use App\Livewire\Auth\LoginPage;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $email, string $password)
    {
        return Livewire::test(LoginPage::class)
            ->set('data.email', $email)
            ->set('data.password', $password)
            ->call('login');
    }

    private function signInWithGoogle(string $email, ?string $hd = null, bool $verified = true)
    {
        $google = (new SocialiteUser)
            ->setRaw(['hd' => $hd, 'email_verified' => $verified])
            ->map(['id' => 1, 'email' => $email]);
        $provider = Mockery::mock(Provider::class);
        $provider->shouldReceive('user')->andReturn($google);
        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);

        return $this->get(route('login.google.callback'));
    }

    public function test_user_lands_on_the_page_named_by_their_role(): void
    {
        $user = User::factory()->create(['password' => 'secret']);
        $user->assignRole(Role::create(['name' => 'admin', 'type' => 'admin.users', 'guard_name' => 'web']));

        $this->login($user->email, 'secret')->assertRedirect(route('admin.users'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_user_without_role_can_log_in(): void
    {
        $user = User::factory()->create(['password' => 'secret']);

        $this->login($user->email, 'secret')->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_login_locks_after_five_failed_attempts(): void
    {
        $user = User::factory()->create(['password' => 'secret']);

        foreach (range(1, 5) as $i) {
            $this->login($user->email, 'wrong');
        }

        $this->login($user->email, 'secret')->assertNoRedirect();

        $this->assertGuest();
    }

    public function test_admin_pages_need_permission(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/users')->assertForbidden();
    }

    public function test_password_change_ends_existing_sessions(): void
    {
        $user = User::factory()->create(['password' => 'old']);

        // auth.session runs before the permission check, so a 403 still stores the password hash.
        $this->actingAs($user)->get('/admin/users')->assertForbidden();

        $user->update(['password' => 'new']);

        $this->get('/admin/users')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_logout_only_accepts_post(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/logout')->assertMethodNotAllowed();
        $this->assertAuthenticatedAs($user);

        $this->post('/logout')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_google_login_without_a_domain_accepts_any_verified_existing_account(): void
    {
        $user = User::factory()->create(['email' => 'anu@gmail.com']);

        $this->signInWithGoogle('nobody@gmail.com')->assertRedirect(route('login'));
        $this->signInWithGoogle('Anu@gmail.com', verified: false)->assertRedirect(route('login'));
        $this->assertGuest();

        $this->signInWithGoogle('Anu@gmail.com')->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_google_domain_limits_sign_in_to_that_workspace(): void
    {
        config(['services.google.domain' => 'Example.org']);
        $user = User::factory()->create(['email' => 'anu@example.org']);
        User::factory()->create(['email' => 'anu@gmail.com']);

        $this->signInWithGoogle('anu@example.org', hd: 'gmail.com')->assertRedirect(route('login'));
        $this->signInWithGoogle('anu@example.org', hd: 'example.org', verified: false)->assertRedirect(route('login'));
        $this->signInWithGoogle('anu@gmail.com')->assertRedirect(route('login'));
        $this->signInWithGoogle('nobody@example.org', hd: 'example.org')->assertRedirect(route('login'));
        $this->assertGuest();

        $this->signInWithGoogle('Anu@example.org', hd: 'example.org')->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($user);
    }
}
