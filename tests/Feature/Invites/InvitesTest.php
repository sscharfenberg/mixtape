<?php

namespace Tests\Feature\Invites;

use App\Models\Invite;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * INVITES FROM THE DASHBOARD — `GET /dashboard/invites`, `POST /invites`, `DELETE /invites/{invite}`.
 *
 * What is pinned here is what the server decides:
 *
 *   - THE ROLE GATES MINTING AND THE PAGE. An admin may; a listener gets 403 on both, because
 *     onboarding people is the one thing the admin role adds (App\Enums\UserRole).
 *   - THE LIST IS THE READER'S OWN. Another admin's invites and those minted at the shell (no
 *     owner) appear on nobody else's page, and the split into live and expired is the server's.
 *   - THE MINT HANDS BACK THE ONLY COPY OF THE LINK, as JSON, and stores only the hash — and the
 *     link it hands back is one the register page actually accepts.
 *   - WITHDRAWING IS THE MINTER'S, and anybody else's id answers 404 rather than 403, so a refusal
 *     cannot confirm that an outstanding invite exists.
 */
class InvitesTest extends TestCase
{
    use RefreshDatabase;

    /** An invite owned by `$owner` (or by nobody), valid for `$days` from now — negative for lapsed. */
    private function invite(?User $owner, int $days = 7, ?string $note = null): Invite
    {
        return Invite::query()->create([
            'user_id' => $owner?->id,
            'token' => Invite::hashCode(bin2hex(random_bytes(8))),
            'note' => $note,
            'valid_until' => now()->addDays($days),
        ]);
    }

    /** Pull the plaintext code back out of a registration link. */
    private function codeOf(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return (string) $query['code'];
    }

    public function test_the_shared_user_carries_the_capability_rather_than_the_role(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('auth.user.canInvite', false)
                ->missing('auth.user.role')
                ->where('hasInvites', false)
            );

        $admin = User::factory()->admin()->create();
        $this->invite($admin);

        $this->actingAs($admin)
            ->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('auth.user.canInvite', true)
                ->where('hasInvites', true)
            );
    }

    public function test_a_listener_may_neither_open_the_page_nor_mint(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/dashboard/invites')->assertForbidden();
        $this->actingAs($user)->postJson('/invites', ['note' => 'Oma'])->assertForbidden();

        $this->assertSame(0, Invite::query()->count());
    }

    public function test_a_guest_is_sent_to_the_login_page(): void
    {
        $this->get('/dashboard/invites')->assertRedirect('/login');
        $this->postJson('/invites')->assertUnauthorized();
    }

    public function test_the_page_lists_only_the_readers_own_invites_split_by_whether_they_still_work(): void
    {
        $admin = User::factory()->admin()->create();
        $later = $this->invite($admin, 10, 'Oma');
        $sooner = $this->invite($admin, 2, 'Opa');
        $lapsedLongAgo = $this->invite($admin, -5);
        $lapsedYesterday = $this->invite($admin, -1);
        // Neither of these is the reader's, and neither may appear: a colleague's, and one made at
        // the shell, which belongs to no account at all.
        $this->invite(User::factory()->admin()->create(), 7, 'Not yours');
        $this->invite(null, 7, 'From the shell');

        $this->actingAs($admin)
            ->get('/dashboard/invites')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Dashboard/Invites/InvitesPage')
                // Soonest to expire first — the one a reader should chase up.
                ->where('invites.0.id', $sooner->id)
                ->where('invites.0.note', 'Opa')
                ->where('invites.1.id', $later->id)
                ->has('invites', 2)
                // Most recently lapsed first, and no row carries a URL: none is stored.
                ->where('expiredInvites.0.id', $lapsedYesterday->id)
                ->where('expiredInvites.1.id', $lapsedLongAgo->id)
                ->where('expiredInvites.0.note', null)
                ->missing('invites.0.url')
                ->where('canMint', true)
                ->where('lifetimeDays', Invite::LIFETIME_DAYS)
                ->where('maxDays', Invite::MAX_DAYS)
            );
    }

    public function test_minting_stores_only_the_hash_and_hands_back_a_link_the_register_page_accepts(): void
    {
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)
            ->postJson('/invites', ['note' => '  Oma  ', 'days' => 14])
            ->assertCreated()
            ->assertJsonStructure(['id', 'url', 'validUntil']);

        $code = $this->codeOf($response->json('url'));
        $invite = Invite::query()->findOrFail($response->json('id'));

        $this->assertSame(Invite::hashCode($code), $invite->token);
        $this->assertSame($admin->id, $invite->user_id);
        // Trimmed before storing, so the list prints the name and not its padding.
        $this->assertSame('Oma', $invite->note);
        $this->assertTrue($invite->valid_until->between(now()->addDays(14)->subMinute(), now()->addDays(14)->addMinute()));

        // Signed out, the link is what a new person meets — and it has to open the form.
        auth()->logout();
        $this->get($response->json('url'))->assertOk();
    }

    public function test_a_blank_note_is_stored_as_none_and_the_lifetime_defaults_to_seven_days(): void
    {
        $admin = User::factory()->admin()->create();

        $id = $this->actingAs($admin)->postJson('/invites', ['note' => '   '])->assertCreated()->json('id');
        $invite = Invite::query()->findOrFail($id);

        $this->assertNull($invite->note);
        $this->assertTrue($invite->valid_until->between(now()->addDays(Invite::LIFETIME_DAYS)->subMinute(), now()->addDays(Invite::LIFETIME_DAYS)->addMinute()));

        // A BLANK lifetime is the default too — it reaches the request as a present null
        // (ConvertEmptyStringsToNull), not as a missing key.
        $this->actingAs($admin)->postJson('/invites', ['note' => 'Oma', 'days' => ''])->assertCreated();
    }

    public function test_the_lifetime_must_be_a_whole_number_of_days_within_the_ceiling(): void
    {
        $admin = User::factory()->admin()->create();

        foreach ([0, Invite::MAX_DAYS + 1, 'soon'] as $days) {
            $this->actingAs($admin)
                ->postJson('/invites', ['days' => $days])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('days');
        }

        $this->actingAs($admin)
            ->postJson('/invites', ['note' => str_repeat('x', 256)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('note');

        $this->assertSame(0, Invite::query()->count());
    }

    public function test_the_minter_withdraws_an_invite_and_its_link_stops_working(): void
    {
        $admin = User::factory()->admin()->create();
        $url = $this->actingAs($admin)->postJson('/invites', ['note' => 'Oma'])->json('url');
        $invite = Invite::query()->sole();

        $this->actingAs($admin)
            ->from('/dashboard/invites')
            ->delete("/invites/{$invite->id}")
            ->assertRedirect('/dashboard/invites')
            ->assertSessionHas('type', 'success');

        $this->assertModelMissing($invite);

        auth()->logout();
        // The register page bounces an unknown code back to the login page.
        $this->get($url)->assertRedirect();
    }

    public function test_nobody_else_may_withdraw_it_and_the_refusal_does_not_confirm_it_exists(): void
    {
        $admin = User::factory()->admin()->create();
        $theirs = $this->invite(User::factory()->admin()->create());
        $fromTheShell = $this->invite(null);

        $this->actingAs($admin)->delete("/invites/{$theirs->id}")->assertNotFound();
        $this->actingAs($admin)->delete("/invites/{$fromTheShell->id}")->assertNotFound();

        $this->assertModelExists($theirs);
        $this->assertModelExists($fromTheShell);
    }

    public function test_an_account_no_longer_an_admin_keeps_its_list_to_withdraw_from_but_may_not_mint(): void
    {
        // Withdrawing only ever destroys a capability, so it follows ownership, not the role — and
        // the page is where withdrawing happens, so the page follows ownership too.
        $former = User::factory()->create();
        $invite = $this->invite($former, 7, 'Oma');

        $this->actingAs($former)
            ->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('hasInvites', true));

        $this->actingAs($former)
            ->get('/dashboard/invites')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canMint', false)
                ->where('invites.0.id', $invite->id)
            );

        $this->actingAs($former)->postJson('/invites', ['note' => 'more'])->assertForbidden();
        // Their LAST invite gone, the page they pressed it on is closed to them — so the redirect
        // goes to the dashboard rather than back into a 403 that would swallow the flash.
        $this->actingAs($former)
            ->from('/dashboard/invites')
            ->delete("/invites/{$invite->id}")
            ->assertRedirect('/dashboard')
            ->assertSessionHas('type', 'success');

        $this->assertModelMissing($invite);
        $this->actingAs($former)->get('/dashboard/invites')->assertForbidden();
    }

    public function test_a_note_that_is_not_text_is_refused_rather_than_breaking_the_request(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->postJson('/invites', ['note' => ['x']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('note');
    }

    public function test_deleting_the_account_takes_its_outstanding_invites_with_it(): void
    {
        $admin = User::factory()->admin()->create();
        $invite = $this->invite($admin);
        $fromTheShell = $this->invite(null);

        $admin->delete();

        $this->assertModelMissing($invite);
        $this->assertModelExists($fromTheShell);
    }
}
