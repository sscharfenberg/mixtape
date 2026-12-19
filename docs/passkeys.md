# Passkeys

A passkey is a **second way into an account, never a replacement for the first.** The password keeps
working beside every passkey an account holds, nobody is asked to make one, and removing the last
one leaves the account exactly as it was before. Every sentence the reader meets is written against
the one confusion passkeys cause — *"do I lose my password?"* — so the dashboard says the password
keeps working before it says anything else, and the remove dialog says it again.

The server half is [laravel/passkeys](https://github.com/laravel/passkeys), switched on through
Fortify (`Features::passkeys(['confirmPassword' => true])` in `config/fortify.php`). The browser half
is [@simplewebauthn/browser](https://simplewebauthn.dev/) called directly, not the package's own
client: the login page needs the credential id of a refused passkey (for the Signal API below), its
own CSRF token, and its own reading of what went wrong.

## Signing in

The login page offers passkeys two ways (`pages/Auth/usePasskeyLogin.ts`):

- **In the name field's autofill.** The field's `autocomplete` is `username webauthn`, so a reader with
  a passkey finds it in the same list as their saved passwords, and a reader without one sees nothing
  new. This is the way most people will use.
- **The "sign in with a passkey" button**, for everything autofill cannot reach: a browser without
  passkey autofill, a hardware key, a phone signing in on somebody else's computer. A framed note
  under it (a `FormLegend`, so it stays legible over the button's glow) says two things: what the
  browser is about to ask for, because "passkey" alone is a word many readers have not met, and that
  a passkey is made on the dashboard after a password sign-in — the reader who presses the button
  without one meets an empty browser dialog, and nothing else on the page says why.

**One challenge serves both.** laravel/passkeys keeps one set of options in the session and uses it up
only when an assertion is POSTed, so the challenge fetched on load is offered through autofill and
handed to the button. That is what lets the button start the browser's dialog with **nothing awaited
in front of it** — not a request, not even a resolved promise. Safari has refused a WebAuthn call that
a network round trip separates from the click that asked for it, and it refuses with the same
`NotAllowedError` a closed dialog gives, so the press would simply do nothing and say nothing. The
challenge is therefore fetched on load **whether or not the browser has autofill to offer it
through**, and held as a plain value once it arrives. Pressing the button aborts the pending autofill
request and runs on the same challenge.

Four rules follow, each guarding a specific failure:

- **A new challenge is fetched only after a POST**, because only a POST spends one (the package pulls
  it from the session before it checks anything). A closed dialog spends nothing.
- **A challenge that failed to arrive is not kept.** A 429 at page load (everybody behind one address
  shares the ceiling) or a dropped connection is asked for again by the next caller, and the button
  tries once more before it reports anything — "wait a moment" for a 429, "try again" otherwise.
- **Autofill never starts while the button's ceremony runs.** Starting a ceremony aborts the one
  before it, so an autofill request armed a moment late — its challenge arriving just after the
  button was pressed — would close the dialog the reader just opened.
- **Autofill re-arms only after a server answer or a closed button dialog**, never after its own
  error: each of those needs the reader to act first, so re-arming cannot loop on a browser that
  refuses the conditional request at once.

What a passkey sign-in does once the server accepts it:

- **It lands where a password sign-in lands** — the link the reader was bounced from, else
  `App\Services\Auth\LandingPage` — through `App\Http\Responses\PasskeyLoginResponse`. Two ways
  through one door landing in different places would be a difference nobody chose.
- **It asks for no two-factor code.** A passkey is already two factors: the device that holds the key,
  and the fingerprint, face or PIN that unlocks it (the package requires user verification). The
  button is withdrawn at the code step for the same reason — a passkey there would skip the code the
  reader is being asked for.
- **"Stay signed in" applies to both ways in**, read when the assertion is posted rather than when
  autofill was armed (which happens on load, before the reader has decided).
- **An unverified account is held at the same gate as a password sign-in**
  (`Passkeys::authorizeLoginUsing` in `FortifyServiceProvider`). Without it, a passkey would be a way
  round email verification; the refusal carries the same sentence the password form shows.

What it says when it is refused:

- **A closed dialog says nothing.** The reader knows they closed it, and a red message for their own
  choice reads as the app failing.
- **A passkey the server no longer knows** is reported under its own error key, `unknown_credential`
  (`App\Actions\Passkeys\VerifyPasskey` replaces the package's generic one), so the page can say
  *"this passkey is no longer registered here, use your password"* — and tell the browser to forget
  it (see the Signal API below). This is the common failure: a passkey removed from the dashboard
  while a password manager on another device still offers it.
- Everything else is a plain *"that did not work, try again or use your password"*.

## Discovery: the offer in the welcome toast

Signing in lands on the music, not on the dashboard where passkeys live, so without an offer nobody
would come across the feature. **The welcome toast after a password sign-in is the one place
passkeys are advertised** (`App\Http\Responses\Concerns\FlashesWelcome`): its sentence mentions
that signing in with a fingerprint, face or PIN is possible **if the reader wants to**, and that the
password keeps working either way — an offer, never an instruction — and it carries a link to the
dashboard's passkey section.

- **Only after a PASSWORD sign-in** — both paths, with and without a two-factor code — **and only
  while the account holds no passkey.** A reader who has one has heard the news, and a passkey sign-in
  obviously needs no advert.
- **Decided on the account, never on the browser.** Whether *this* device can make a passkey is a
  question only the page can answer, and the section the link leads to says so where it cannot.
- **The toast stays longer and holds still while the reader is on it** — pointer over it or focus
  inside it (`pauseToast` / `resumeToast` in `useToast`) — because it carries a link: three seconds is
  enough to read "welcome back", not to decide to click.

## The dashboard section

`pages/Dashboard/Passkeys/`, right after the password section because both are ways in, and drawn only
while the feature is on.

- **Adding is one press.** No name to type first: the server names the passkey after the password
  manager that holds it, from its AAGUID ("iCloud Keychain", "Google Password Manager"), falling back
  to "Passkey" (`Dashboard\PasskeyController::store`). That is the most useful name a row can have —
  a synced passkey lives in that manager on all of the reader's devices, so the manager is the answer
  to "which one is this?". The toast says what it was called and how to use it next time; the row can
  be renamed.
- **The press reaches the browser's dialog with nothing awaited**, for the login button's reason: the
  registration challenge is fetched when the section mounts (`prepare` in `usePasskeyManagement`). A
  prefetch that answered 423 serves as well — the press opens the password prompt without a request.
  Each fetch **replaces** the challenge the session holds, so a press never fetches beside one in
  flight (it waits for it), and each challenge is used once: the next is fetched as soon as an
  attempt ends, and again after a removal, whose passkey the old one's `excludeCredentials` still
  names. Only after the password prompt do two requests stand between a press and the dialog; a
  Safari that refuses that closes the prompt with the challenge ready, and the next press works.
- **The password is asked for only when the server asks.** Adding and removing sit behind
  `password.confirm`, which stays satisfied for `auth.password_timeout` after a confirmation — and
  the prompt says for how long ("for the next 3 hours"), from that same setting
  (`passwordConfirmSeconds`), rather than a vague "for a while". So the section simply
  tries; a JSON request answers **423** while confirmation is due, the section opens a password prompt,
  and confirming re-runs exactly the refused action from the prompt's own button press — so for
  "add", the browser's dialog follows a click the reader has just made. The password is required at
  all because a passkey is a permanent way into the account, and an unattended session on a shared
  computer must not be enough to plant one. **Renaming needs no password**: a name changes nothing
  about who can sign in.
- **Each row says when the passkey was added and when it was last used**, "never" included —
  that is the fact a reader checks before removing one.
- **Every new passkey is announced by mail** (`App\Notifications\PasskeyAddedNotification`), under the
  name its row carries, with a link to the section. A passkey **outlives a password change** — it is a
  separate way in, and a reader changing their password for any other reason must not lose it — and
  signing in with one asks for no two-factor code. So somebody who once knew the password could plant
  one and keep it through the change meant to lock them out; the mail is what stops that happening
  unnoticed. It says what to do if it was not the reader: remove the passkey, change the password. A
  mail server that refuses is logged, never turned into a failure of an addition that succeeded.
- **Removing asks first**, names the passkey (a list of similar rows is where a per-row button hits the
  neighbour of the one meant), says the password keeps working, and says where to delete the passkey
  if the device still offers it afterwards.
- **On Android, a line names Chrome's "Autofill using another service" setting** (Settings →
  Autofill services). Without it Chrome never asks a password manager other than Google's, even one
  Android lists as the preferred service: a passkey synced from another device is missing at sign-in,
  and adding one offers only another device or a security key, because no app on the phone answers.
  The app cannot read the setting, so every Android reader in a browser that can make a passkey sees
  the line (`/Android/` in the user agent).
- **A browser that cannot do WebAuthn** gets the list (a passkey made elsewhere can still be renamed or
  removed) and a sentence instead of the button — never a button that cannot work.
- **A password manager that already holds a passkey for this account** refuses a second one (the
  server sends the account's credentials as `excludeCredentials`); the section says so in so many words,
  because otherwise it reads as the feature failing.

**No authenticator icons.** The package can supply each password manager's logo, but as `data:` URIs,
which the app's Content-Security-Policy (`img-src 'self'`) refuses — so rows carry the app's own passkey
glyph and the provider's name.

## Keeping the browser in step: the Signal API

A password manager does not learn on its own that a passkey stopped working here; without help it
offers a removed passkey at every visit. Where the browser has the WebAuthn Signal API, the app tells
it — fire and forget, since a browser without it changes nothing the reader can see:

| Signal | Sent when | From |
|---|---|---|
| `unknownCredential` | the server answers `unknown_credential` to a sign-in | the login page, with the refused credential's id |
| `allAcceptedCredentials` | a passkey has been removed **and the list has been reloaded** | the dashboard, from the reloaded props |
| `currentUserDetails` | the dashboard loads for an account with at least one passkey | the dashboard |

**`allAcceptedCredentials` is sent from fresh props only.** It tells the password manager to hide every
passkey for this account that is not in the list, so a list read from props that predate a passkey —
a page restored from history, a second tab — would hide a passkey that works. It is sent from the
reload that follows a removal, the one moment the list is known to be the server's current answer.

The dashboard sends the account's id for these as `passkeyAccount.userId`: the user handle, base64url,
**byte for byte as registration handed it to the browser** — a different spelling matches nothing and
the browser updates nothing. `PasskeyManagementTest` pins the two against each other, and the E2E spec
proves it in Chromium by watching the virtual authenticator drop the removed passkey.

## The relying party, and changing the host

A passkey is bound to a **relying party id** — the host of `APP_URL` (Fortify's default) — and to the
origins the server accepts, `[APP_URL]`. Two consequences worth knowing before they bite:

- **Changing the canonical host strands every passkey.** A passkey made for the old name is never
  offered on the new one. Nothing breaks — everyone signs in with their password once and adds a
  passkey again — but the readers have to be told, and the old rows linger on their dashboards until
  removed. The self-hosting guide lists this with the host change
  ([`04-going-public.md`](self-hosting/04-going-public.md#step-5--app-production-config)).
- **`PASSKEYS_RELYING_PARTY_ID` and `PASSKEYS_ALLOWED_ORIGINS`** (comma-separated) override both. A
  real instance needs neither; they exist for the E2E run, whose server answers on `127.0.0.1` — an
  address WebAuthn refuses as a relying party — so the passkey spec uses `localhost` instead. A blank
  value counts as unset.

The **user handle** is an HMAC of the account's table and id under `APP_KEY`, and it is stored inside
each passkey's credential record. Rotating `APP_KEY` therefore does not stop existing passkeys signing
in — the stored handle is what they are checked against — but it changes the id the Signal API sends,
so a password manager can no longer be updated for passkeys made before the rotation, and one made
after it is filed under a second entry for the same account.

## Server, in one place

- **Routes** are in `routes/web.auth.php`, because `Fortify::ignoreRoutes()` switches the package's
  off too. Fetching a challenge and checking a sign-in go to the package's controllers; storing,
  renaming and removing go to `Dashboard\PasskeyController`, behind FormRequests in
  `app/Http/Requests/Dashboard/Passkeys/` that answer **404, never 403**, for somebody else's passkey.
- **`App\Models\Passkey`** is the package's model with UUID keys, like every other user-owned row.
  Deleting an account takes its passkeys with it (foreign key, cascade).
- **Every throttle names its bucket.** The sign-in pair is per IP and is not the `login` limiter: there
  is no secret to guess — an assertion is a signature only the device holding the key can make — so
  the ceiling protects the server's work. The options route is the loose one (the login page fetches
  it on every load).
- **Failures are not written to the `auth` log.** The common failure is a removed passkey still offered
  by a password manager, and banning a reader's address for that would be fail2ban punishing the
  honest case.
- **Only "none" attestation is accepted**, the package's choice: any authenticator may hold a passkey
  here, and no hardware certificate is checked. An instance for family and friends has no reason to
  restrict which devices they use.

## Testing

- **PHPUnit drives the real WebAuthn checks.** `Tests\Support\SoftwareAuthenticator` is a P-256 key
  that registers and signs exactly as a browser's authenticator would ("none" attestation, ES256,
  user verified), so `PasskeyLoginTest` and `PasskeyManagementTest` run the package's validators —
  challenge, origin, relying-party hash, signature — rather than a fake of them. `RegistersPasskeys`
  gives a user a passkey without the HTTP round trip, for tests whose subject is what happens after.
- **Playwright runs a passkey's whole life** in `tests/e2e/guest/passkeys.spec.ts`, with Chromium's
  virtual authenticator over CDP. See [`testing.md`](testing.md) for the two things that make it work:
  the `localhost` origin, and the virtual authenticator answering autofill on its own.
