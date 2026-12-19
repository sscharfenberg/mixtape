<?php

namespace Tests\Feature\Scrobbling;

use App\Models\Play;
use App\Models\ScrobbleToken;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Where a reader connects a phone and disconnects it again — the devices page, its guide, and
 * the two writes behind them (docs/scrobbling.md → Devices).
 *
 * What is pinned is what the reader relies on without seeing it: the token reaching the page
 * once and never being stored, the limit of devices, a stranger's device answering as if it did
 * not exist, and a disconnect that stops the phone at once while keeping what it already sent.
 */
class ScrobbleTokensTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_is_sent_to_the_login_page(): void
    {
        $this->get('/dashboard/scrobbling')->assertRedirect('/login');
        $this->get('/dashboard/scrobbling/guide')->assertRedirect('/login');
        $this->postJson('/scrobble-tokens', ['name' => 'Pixel'])->assertUnauthorized();
    }

    public function test_the_page_lists_only_the_readers_own_devices_with_the_address_to_enter(): void
    {
        config(['app.url' => 'https://mixtape.example.com']);
        $reader = User::factory()->create();
        $first = ScrobbleToken::mint($reader, 'Pixel')['token'];
        $this->travel(1)->minutes();
        $second = ScrobbleToken::mint($reader, 'Tablet')['token'];
        $second->forceFill(['matched_count' => 12, 'unmatched_count' => 3, 'last_used_at' => now()])->save();
        ScrobbleToken::mint(User::factory()->create(), 'Somebody else');

        $this->actingAs($reader)
            ->get('/dashboard/scrobbling')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Dashboard/Scrobbling/ScrobblingPage')
                ->has('tokens', 2)
                ->where('tokens.0.id', $first->id)
                ->where('tokens.0.name', 'Pixel')
                ->where('tokens.0.lastUsedAt', null)
                ->where('tokens.1.name', 'Tablet')
                ->where('tokens.1.matched', 12)
                ->where('tokens.1.unmatched', 3)
                ->where('tokens.1.lastUsedAt', $second->fresh()->last_used_at->toIso8601String())
                ->missing('tokens.0.token_hash')
                ->where('endpoint', 'https://mixtape.example.com/api/listenbrainz')
                ->where('maxTokens', ScrobbleToken::MAX_PER_USER));
    }

    public function test_the_guide_carries_the_instances_address(): void
    {
        config(['app.url' => 'https://mixtape.example.com/']);

        $this->actingAs(User::factory()->create())
            ->get('/dashboard/scrobbling/guide')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Dashboard/Scrobbling/Guide/ScrobblingGuidePage')
                ->where('endpoint', 'https://mixtape.example.com/api/listenbrainz'));
    }

    public function test_connecting_a_device_hands_back_the_token_once_and_stores_only_its_hash(): void
    {
        config(['app.url' => 'https://mixtape.example.com']);
        $reader = User::factory()->create();

        $response = $this->actingAs($reader)
            ->postJson('/scrobble-tokens', ['name' => '  Pixel 8  '])
            ->assertCreated()
            ->assertJsonPath('name', 'Pixel 8')
            ->assertJsonPath('endpoint', 'https://mixtape.example.com/api/listenbrainz');

        $plaintext = (string) $response->json('token');
        $this->assertStringStartsWith(ScrobbleToken::PREFIX, $plaintext);

        $stored = ScrobbleToken::query()->findOrFail($response->json('id'));
        $this->assertSame($reader->id, $stored->user_id);
        $this->assertSame(hash('sha256', $plaintext), $stored->token_hash);
        $this->assertDatabaseMissing('scrobble_tokens', ['token_hash' => $plaintext]);

        // and the phone can use it straight away
        $this->getJson('/api/listenbrainz/1/validate-token', ['Authorization' => 'Token '.$plaintext])
            ->assertJsonPath('valid', true)
            ->assertJsonPath('user_name', $reader->name);
    }

    public function test_a_device_needs_a_name_of_at_most_sixty_characters(): void
    {
        $reader = User::factory()->create();

        foreach (['', '   ', str_repeat('x', 61)] as $name) {
            $this->actingAs($reader)
                ->postJson('/scrobble-tokens', ['name' => $name])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('name');
        }

        $this->assertSame(0, ScrobbleToken::query()->count());
    }

    public function test_an_account_may_connect_at_most_the_limit_of_devices(): void
    {
        $reader = User::factory()->create();
        for ($i = 0; $i < ScrobbleToken::MAX_PER_USER; $i++) {
            ScrobbleToken::mint($reader, "Phone {$i}");
        }

        $this->actingAs($reader)
            ->postJson('/scrobble-tokens', ['name' => 'One more'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');

        // somebody else's devices are no part of this reader's count
        $this->actingAs(User::factory()->create())
            ->postJson('/scrobble-tokens', ['name' => 'Pixel'])
            ->assertCreated();
    }

    public function test_disconnecting_stops_the_phone_at_once_and_keeps_what_it_already_reported(): void
    {
        $reader = User::factory()->create();
        ['token' => $token, 'plaintext' => $plaintext] = ScrobbleToken::mint($reader, 'Pixel');
        $play = Play::query()->create(['user_id' => $reader->id, 'track_id' => Track::factory()->create()->id, 'played_at' => now()]);

        $this->actingAs($reader)
            ->from('/dashboard/scrobbling')
            ->delete("/scrobble-tokens/{$token->id}")
            ->assertRedirect('/dashboard/scrobbling')
            ->assertSessionHas('message', __('flash.scrobbleToken.revoked', ['name' => 'Pixel']));

        $this->assertModelMissing($token);
        $this->assertModelExists($play);
        $this->postJson('/api/listenbrainz/1/submit-listens', ['listen_type' => 'playing_now', 'payload' => []], ['Authorization' => 'Token '.$plaintext])
            ->assertUnauthorized();
    }

    public function test_somebody_elses_device_answers_as_if_it_did_not_exist(): void
    {
        $token = ScrobbleToken::mint(User::factory()->create(), 'Pixel')['token'];

        $this->actingAs(User::factory()->create())
            ->delete("/scrobble-tokens/{$token->id}")
            ->assertNotFound();

        $this->assertModelExists($token);
    }

    public function test_the_ceiling_holds_where_the_token_is_written_too(): void
    {
        // The request counts first and the mint writes later; requests sent at once all count
        // below the ceiling. The mint checks again under a lock, with the same message.
        $reader = User::factory()->create();
        for ($i = 0; $i < ScrobbleToken::MAX_PER_USER; $i++) {
            ScrobbleToken::mint($reader, "Phone {$i}");
        }

        try {
            ScrobbleToken::mint($reader, 'One more');
            $this->fail('An eleventh device was minted.');
        } catch (ValidationException $refused) {
            $this->assertArrayHasKey('name', $refused->errors());
        }

        $this->assertSame(ScrobbleToken::MAX_PER_USER, ScrobbleToken::query()->where('user_id', $reader->id)->count());
    }
}
