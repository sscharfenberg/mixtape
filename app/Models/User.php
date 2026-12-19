<?php

namespace App\Models;

use App\Enums\Locale;
use App\Enums\UserRole;
use App\Notifications\PasswordResetLinkNotification;
use App\Notifications\VerifyEmailNotification;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\Features;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

// The two-factor columns are neither fillable nor visible. Fortify writes them with forceFill(),
// so nothing needs them mass-assignable, and a secret or a recovery code has no business in a
// serialised user — an Inertia prop, a log line, a JSON answer — however one comes to be made.
#[Fillable(['name', 'email', 'password', 'locale'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    // HasUuids: the users table uses a uuid primary key (see the create_users_table
    // migration), so Eloquent must generate a UUID on insert instead of relying on
    // auto-increment. TwoFactorAuthenticatable backs the two_factor_* columns on the
    // table and powers the 2FA feature (config/fortify.php → twoFactorAuthentication).
    // PasskeyAuthenticatable gives the `passkeys` relation and the WebAuthn user entity
    // (config/fortify.php → passkeys; docs/passkeys.md).
    use HasFactory, HasUuids, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * The account name a password manager files this reader's passkey under: the login NAME.
     *
     * The package defaults to the e-mail address, which is the wrong one here — the login form
     * asks for the name (`Fortify::username()`), so a password manager has already saved the
     * password under it, and a passkey filed under the address would sit beside it as a second,
     * unrelated-looking account. Filed under the name, the two are one entry.
     */
    public function getPasskeyUsername(): string
    {
        return $this->name;
    }

    /**
     * The longer label shown beside the account name — also the login name.
     *
     * Nothing better exists: there is no display name on an account, and the e-mail address
     * would put the second identifier back into the picker that the method above keeps out.
     */
    public function getPasskeyDisplayName(): string
    {
        return $this->name;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'locale' => Locale::class,
            'role' => UserRole::class,
        ];
    }

    /**
     * The user's preferred locale, honoured by Laravel when localizing queued
     * mail / notifications (Illuminate\Contracts\Translation\HasLocalePreference),
     * so a verification or password-reset email goes out in their language
     * regardless of the request that triggered it.
     */
    public function preferredLocale(): string
    {
        return $this->locale?->value ?? config('app.locale');
    }

    /**
     * Send the email verification notification — but only when the feature is
     * enabled (config/fortify.php). Overrides the framework default so we send
     * our own German VerifyEmailNotification instead of Laravel's built-in mail.
     * Invoked by the framework's SendEmailVerificationNotification listener when
     * the Registered event fires on sign-up.
     */
    public function sendEmailVerificationNotification(): void
    {
        if (! Features::enabled(Features::emailVerification())) {
            return;
        }

        $this->notify(new VerifyEmailNotification);
    }

    /**
     * Send the password reset notification.
     *
     * Overrides the framework default so we send our own German
     * PasswordResetLinkNotification instead of Laravel's built-in mail.
     * Invoked by Password::broker()->sendResetLink() (App\Http\Controllers\
     * Auth\ForgotController).
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new PasswordResetLinkNotification($token));
    }

    /** The user's saved playlists — the ones they OWN. @return HasMany<Playlist, $this> */
    public function playlists(): HasMany
    {
        return $this->hasMany(Playlist::class);
    }

    /** The mixes this account keeps — rule sets over its own stars and listening (docs/mixes.md). @return HasMany<Mix, $this> */
    public function mixes(): HasMany
    {
        return $this->hasMany(Mix::class);
    }

    /**
     * Other people's playlists this user may edit (Playlist::collaborators).
     *
     * @return BelongsToMany<Playlist, $this>
     */
    public function sharedPlaylists(): BelongsToMany
    {
        return $this->belongsToMany(Playlist::class, 'playlist_collaborators')
            ->using(PlaylistCollaborator::class)
            ->withTimestamps();
    }

    /**
     * The user's .m3u export presets — the devices they export playlists FOR.
     *
     * @return HasMany<ExportPreset, $this>
     */
    public function exportPresets(): HasMany
    {
        return $this->hasMany(ExportPreset::class);
    }

    /** The user's listen history. @return HasMany<Play, $this> */
    public function plays(): HasMany
    {
        return $this->hasMany(Play::class);
    }

    /**
     * The devices this account scrobbles from — one token each (docs/scrobbling.md).
     *
     * @return HasMany<ScrobbleToken, $this>
     */
    public function scrobbleTokens(): HasMany
    {
        return $this->hasMany(ScrobbleToken::class);
    }

    /**
     * Whether this account may mint registration invites.
     *
     * Asked of the account rather than of its role at every call site, so the question the UI
     * and the request classes care about ("can they invite?") has one answer and the mapping from
     * role to capability lives in UserRole alone. A model that was just created and not re-read
     * does not carry the column's database default, so a missing role reads as the listener
     * role — never as a reason to grant anything.
     */
    public function canInvite(): bool
    {
        return ($this->role ?? UserRole::User)->canInvite();
    }

    /**
     * Whether this account may open its invites page: it can mint, or it still owns invites to
     * withdraw (an admin made a listener again — ShowInvitesRequest says why that half exists).
     *
     * On the model because two places ask it and must agree: the request that guards the page,
     * and the withdraw action deciding whether to send the reader back to that page or to the
     * dashboard once their last invite is gone.
     */
    public function mayOpenInvites(): bool
    {
        return $this->canInvite() || $this->invites()->exists();
    }

    /**
     * The registration invites this account minted — what its dashboard lists.
     *
     * @return HasMany<Invite, $this>
     */
    public function invites(): HasMany
    {
        return $this->hasMany(Invite::class);
    }

    /** The user's persisted play queue (1:1). @return HasOne<PlayerState, $this> */
    public function playerState(): HasOne
    {
        return $this->hasOne(PlayerState::class);
    }
}
