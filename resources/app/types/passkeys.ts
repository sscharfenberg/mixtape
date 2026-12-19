/******************************************************************************
 * The reader's passkeys, as the dashboard receives them (DashboardController::passkeyProps).
 *
 * Raw on the wire, like every other prop here: instants are ISO-8601 and formatted in the
 * reader's locale on the client.
 *****************************************************************************/

/** One passkey the reader may sign in with. */
export type Passkey = {
    /** UUID — :key, and the route parameter for rename and remove. */
    id: string;
    /** The password manager that holds it ("iCloud Keychain"), "Passkey", or the reader's own name for it. */
    name: string;
    /** The credential id, base64url — handed to the browser when the list changes (the Signal API). */
    credentialId: string;
    /** When it was added. */
    createdAt: string | null;
    /** When it last signed the reader in; null for one never used. */
    lastUsedAt: string | null;
};

/**
 * What the WebAuthn Signal API calls this account, so the dashboard can keep the reader's
 * password manager in step with the server (docs/passkeys.md → the Signal API).
 */
export type PasskeyAccount = {
    /** The relying party — the host passkeys are bound to. */
    rpId: string;
    /** The user handle, base64url, exactly as registration sent it. */
    userId: string;
    /** The account name a password manager files the passkey under — the login name. */
    name: string;
    /** The longer label beside it — also the login name. */
    displayName: string;
};

/** The two props the passkey section reads; both absent while the feature is off. */
export type PasskeyPageProps = {
    passkeys: Passkey[];
    passkeyAccount: PasskeyAccount;
    /** How long one password confirmation lasts, in seconds (`auth.password_timeout`). */
    passwordConfirmSeconds: number;
};
