<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Laravel\Passkeys\Passkey as BasePasskey;

/**
 * A passkey a reader may sign in with — laravel/passkeys' model, keyed by UUID.
 *
 * THE PACKAGE'S MODEL DOES EVERYTHING ELSE: the credential cast, `last_used_at`, the `user`
 * relation and the `authenticator` label read off the credential's AAGUID ("iCloud Keychain",
 * "Google Password Manager"). This subclass exists for the key alone — the `passkeys` migration
 * records why it is a UUID — and is registered as the package's model in
 * FortifyServiceProvider, so its actions create and look up rows of this class.
 *
 * @property string $id
 * @property string $user_id
 * @property string $name
 */
class Passkey extends BasePasskey
{
    use HasUuids;
}
