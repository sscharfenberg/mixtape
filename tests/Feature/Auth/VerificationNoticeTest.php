<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Auth\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `verification.notice` — where the `verified` middleware sends a signed-in session whose address
 * is no longer confirmed (VerificationNoticeController).
 *
 * THE STATE IS REACHABLE WITHOUT ANY BUG: change the e-mail on one device and every other device
 * signed in to the account is now an unverified session, because ProfileInformationUpdatedResponse
 * signs out only the session that made the change. Without the route every page those devices
 * asked for answered a RouteNotFoundException — a 500 — since the middleware redirects to the
 * name unconditionally.
 */
class VerificationNoticeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_session_whose_address_became_unconfirmed_is_sent_to_the_notice(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        // What the profile form on another device does to this account.
        $user->forceFill(['email' => 'new-address@example.com', 'email_verified_at' => null])->save();

        $this->get('/dashboard')->assertRedirect(route('verification.notice'));
    }

    public function test_the_notice_signs_an_unverified_session_out_to_the_login_form(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get('/verify-email')
            ->assertRedirect('/login')
            ->assertSessionHas('message', __('auth.email_not_verified'))
            ->assertSessionHas('type', 'error');

        $this->assertGuest();
    }

    public function test_a_verified_session_is_not_signed_out_by_the_notice(): void
    {
        // So a link to this URL cannot be used to sign somebody out.
        $user = User::factory()->create();

        $this->actingAs($user)->get('/verify-email')->assertRedirect(LandingPage::path());

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_guest_is_sent_to_the_login_form(): void
    {
        $this->get('/verify-email')->assertRedirect('/login');
    }
}
