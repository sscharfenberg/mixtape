<?php

namespace App\Http\Requests\Auth\Concerns;

use Illuminate\Support\Str;

/**
 * A guest's e-mail address, lower-cased before the rules and the controller see it.
 *
 * Addresses are stored lower-cased — CreateNewUser and UpdateUserProfileInformation fold them on
 * the way in — and every lookup behind these forms is an exact match: the reset broker, the
 * forgot-password and resend-verification queries. Unfolded, `Ada@Example.com` finds nobody, and
 * because those forms answer the same whether an account exists or not (by design, so they
 * cannot enumerate), the reader would never learn why no mail came or why a link was refused.
 */
trait LowercasesEmail
{
    /** Fold `email` when it is a string; anything else is left for the `string` rule to refuse. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower($this->input('email'))]);
        }
    }
}
