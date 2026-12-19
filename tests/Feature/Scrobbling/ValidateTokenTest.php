<?php

namespace Tests\Feature\Scrobbling;

use App\Models\ScrobbleToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `GET /api/listenbrainz/1/validate-token` — what a scrobbler asks when the reader presses its
 * "verify" button (docs/scrobbling.md).
 *
 * Pinned in ListenBrainz's exact shapes, because the app reads them literally: Pano Scrobbler
 * treats a missing `user_name` as "invalid token" — so an unknown token must be a 200 with
 * `valid: false`, not a 401 the app would report as a server fault.
 */
class ValidateTokenTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_valid_token_names_its_owner(): void
    {
        $reader = User::factory()->create(['name' => 'Ashaltiriak']);
        ['plaintext' => $plaintext] = ScrobbleToken::mint($reader, 'Pixel');

        $this->getJson('/api/listenbrainz/1/validate-token', ['Authorization' => 'token '.$plaintext])
            ->assertOk()
            ->assertExactJson(['code' => 200, 'message' => 'Token valid.', 'valid' => true, 'user_name' => 'Ashaltiriak']);
    }

    public function test_verifying_stamps_the_token_as_used(): void
    {
        // The first thing a reader does after pasting the token — and the first sign on the
        // dashboard that the phone has reached the server.
        ['token' => $token, 'plaintext' => $plaintext] = ScrobbleToken::mint(User::factory()->create(), 'Pixel');

        $this->getJson('/api/listenbrainz/1/validate-token', ['Authorization' => 'Token '.$plaintext])->assertOk();

        $this->assertNotNull($token->fresh()->last_used_at);
    }

    public function test_an_unknown_token_is_a_200_saying_invalid(): void
    {
        $this->getJson('/api/listenbrainz/1/validate-token', ['Authorization' => 'token mtsc_nothing'])
            ->assertOk()
            ->assertExactJson(['code' => 200, 'message' => 'Token invalid.', 'valid' => false]);
    }

    public function test_a_revoked_token_is_invalid(): void
    {
        ['token' => $token, 'plaintext' => $plaintext] = ScrobbleToken::mint(User::factory()->create(), 'Pixel');
        $token->delete();

        $this->getJson('/api/listenbrainz/1/validate-token', ['Authorization' => 'token '.$plaintext])
            ->assertOk()
            ->assertJsonPath('valid', false);
    }

    public function test_a_request_without_a_header_is_a_400(): void
    {
        $this->getJson('/api/listenbrainz/1/validate-token')
            ->assertStatus(400)
            ->assertExactJson(['code' => 400, 'error' => 'You need to provide an Authorization token.']);
    }

    public function test_only_the_hash_is_stored(): void
    {
        ['token' => $token, 'plaintext' => $plaintext] = ScrobbleToken::mint(User::factory()->create(), 'Pixel');

        $this->assertStringStartsWith(ScrobbleToken::PREFIX, $plaintext);
        $this->assertSame(hash('sha256', $plaintext), $token->fresh()->token_hash);
        $this->assertDatabaseMissing('scrobble_tokens', ['token_hash' => $plaintext]);
    }
}
