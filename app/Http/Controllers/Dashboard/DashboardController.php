<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Passkey;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Passkeys;

class DashboardController extends Controller
{
    /**
     * Display the authenticated user's dashboard.
     *
     * Where an account is administered: export presets, password, profile,
     * two-factor auth and deletion, preceded by signposts to the reader's share
     * links and their invites. The shares signpost reads a shared prop; the invites
     * one is drawn for an account that may mint (`auth.user.canInvite`, shared) or
     * still owns invites to withdraw (`hasInvites`, sent here — only this page asks).
     *
     * The two-factor section (Dashboard/TwoFactor) is driven by three props:
     * whether the user currently has 2FA enabled, and — read from the feature's
     * options — whether enrollment needs a TOTP confirmation step and whether
     * management actions need a fresh password confirmation.
     *
     * The passkey section (Dashboard/Passkeys) gets the reader's passkeys and the account facts
     * the WebAuthn Signal API needs — both only while the feature is on, see passkeyProps().
     */
    public function __invoke(Request $request): Response
    {
        return Inertia::render('Dashboard/DashboardPage', [
            ...$this->passkeyProps($request->user()),
            'twoFactorEnabled' => $request->user()->hasEnabledTwoFactorAuthentication(),
            // Whether this account owns any invites at all — what draws the invites signpost for
            // an account that is no longer an admin, so it can still withdraw them. `exists()`
            // reads the one indexed foreign key and stops at the first row.
            'hasInvites' => $request->user()->invites()->exists(),
            'requiresConfirmation' => Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm'),
            'requiresPasswordConfirmation' => Features::optionEnabled(Features::twoFactorAuthentication(), 'confirmPassword'),
        ]);
    }

    /**
     * The passkey section's three props, or none while the feature is off.
     *
     * `passkeys` — the reader's own, oldest first, raw (ISO-8601 instants, formatted in the
     * reader's locale on the client). `credentialId` travels too: it is not a secret (a
     * sign-in names it in the clear) and the section hands the full list to the browser.
     *
     * `passkeyAccount` — what the WebAuthn Signal API calls this account: the relying party, the
     * user handle exactly as registration sent it (base64url of the handle's bytes — the same
     * encoding the registration options carry, which PasskeyManagementTest pins), and the name
     * shown in a password manager. The section sends these to the browser on every visit, so
     * a passkey removed here, or a renamed account, is corrected in the password manager too
     * (docs/passkeys.md). The handle is opaque by design (an HMAC of the user's key), so showing
     * it to its own owner reveals nothing.
     *
     * `passwordConfirmSeconds` — how long one password confirmation lets adding and removing
     * through: the very value `password.confirm` reads (`auth.password_timeout`), so the prompt
     * can say "for the next 3 hours" rather than a vague "for a while" that a changed setting
     * would leave untrue. Raw seconds; the client words it in the reader's language.
     *
     * @return array<string, mixed>
     */
    private function passkeyProps(User $user): array
    {
        if (! Features::enabled(Features::passkeys())) {
            return [];
        }

        return [
            'passkeys' => $user->passkeys()
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->map(fn (Passkey $passkey): array => [
                    'id' => $passkey->id,
                    'name' => $passkey->name,
                    'credentialId' => $passkey->credential_id,
                    'createdAt' => $passkey->created_at?->toIso8601String(),
                    'lastUsedAt' => $passkey->last_used_at?->toIso8601String(),
                ])
                ->all(),
            'passkeyAccount' => [
                'rpId' => Passkeys::relyingPartyId(),
                'userId' => rtrim(strtr(base64_encode($user->getPasskeyUserHandle()), '+/', '-_'), '='),
                'name' => $user->getPasskeyUsername(),
                'displayName' => $user->getPasskeyDisplayName(),
            ],
            'passwordConfirmSeconds' => (int) config('auth.password_timeout', 10800),
        ];
    }
}
