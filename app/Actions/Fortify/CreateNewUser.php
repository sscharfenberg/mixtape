<?php

namespace App\Actions\Fortify;

use App\Models\Invite;
use App\Models\User;
use App\Rules\PasswordEntropy;
use App\Rules\ValidInvite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

/**
 * Creates a newly registered user — but only in exchange for a valid one-time
 * invite, and only for a strong-enough password. Bound to Fortify's registration
 * via Fortify::createUsersUsing() in FortifyServiceProvider, so Fortify's
 * RegisteredUserController runs this on POST /register.
 *
 * Validation goes through the injected request (not the $input array) so Inertia
 * Precognition can live-validate a single field on the register form without
 * creating a user (see the precognitive() wrapper below).
 *
 * THE INVITE IS CHECKED FIRST AND ON ITS OWN, live validation included, because every other
 * rule here answers a question about the accounts that already exist or costs real work: two
 * `unique:users` rules would tell a stranger which usernames and addresses are taken (422
 * "taken" against 204 "free", one field at a time), and the zxcvbn score is the most expensive
 * thing an unauthenticated request can ask for. Without a live invite none of them runs.
 */
class CreateNewUser implements CreatesNewUsers
{
    /**
     * Inject the current request so validation runs against it (not the $input
     * array) — that's what lets Inertia Precognition live-validate a single field
     * on the register form without ever creating a user. See create().
     */
    public function __construct(protected Request $request) {}

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        // Normalise the e-mail on the request so precognition, validation and
        // storage all see the lower-cased value (name gets case-insensitivity
        // from its ICU collation; e-mail is simpler to just lower-case).
        if (is_string($this->request->input('email'))) {
            $this->request->merge(['email' => Str::lower($this->request->input('email'))]);
        }

        $this->ensureInvite();

        // precognitive(): on a precognitive request the helper validates only the
        // requested field(s) and short-circuits (no user created); on a real
        // submit it validates everything, then execution falls through to create.
        // `code` is not among these rules: ensureInvite() has already answered for it.
        precognitive(fn () => $this->request->validate([
            'name' => ['required', 'string', 'min:3', 'max:80', 'unique:users'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'string', Password::default(), new PasswordEntropy],
            'password_confirmation' => ['required', 'string', 'same:password'],
        ]));

        return DB::transaction(function () {
            // Re-check + consume the invite under a row lock (race-safe): between
            // the ValidInvite check above and here the row could have been
            // redeemed by someone racing the same link, so this is authoritative.
            $invite = Invite::query()
                ->where('token', Invite::hashCode($this->request->input('code')))
                ->where('valid_until', '>', now())
                ->lockForUpdate()
                ->first();

            if ($invite === null) {
                throw ValidationException::withMessages([
                    'code' => __('rules.invite_invalid'),
                ]);
            }

            $user = User::create([
                'name' => $this->request->input('name'),
                'email' => $this->request->input('email'),
                'password' => Hash::make($this->request->input('password')),
            ]);

            // single-use: spend the invite so the link can never be reused.
            $invite->delete();

            return $user;
        });
    }

    /**
     * Refuse the request unless it carries a live invite, before any other rule is evaluated.
     *
     * A PLAIN VALIDATOR, NOT `$this->request->validate()`, and that is the whole mechanism. The
     * request macro is precognition-aware: it narrows its rules to `Precognition-Validate-Only`
     * and answers 204 when what is left passes — so asked to validate only `name`, it would
     * drop `code`, pass the empty set and wave the request on to the uniqueness check this
     * exists to keep strangers away from. A plain validator ignores that header, so the code is
     * checked on every request, live or real, whichever field is being asked about. The
     * register page posts the code as a hidden input, so an invitee's live validation carries
     * it and passes straight through; a missing, spent or expired code answers 422 on `code`
     * and nothing else.
     *
     * This is the friendly check. The authoritative one is the locked re-read in create().
     */
    private function ensureInvite(): void
    {
        Validator::make($this->request->only('code'), [
            'code' => ['required', 'string', new ValidInvite],
        ])->validate();
    }
}
