<?php

declare(strict_types=1);

namespace App\Http\Requests\Scrobbling;

use App\Models\ScrobbleToken;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * "Connect a device" — `POST /scrobble-tokens`, from the dashboard's scrobbling page.
 *
 * ANY SIGNED-IN READER, about their own account: a token writes listens to its minter's history and
 * nobody else's, so there is no subject to own and no role to check.
 *
 * THE NAME IS THE ONLY FIELD, and it is required: the token itself is shown once, so the name is
 * the reader's one way to tell "Pixel" from "Laptop" when one of them has to be revoked.
 */
class StoreScrobbleTokenRequest extends FormRequest
{
    /** Trimmed before the rules run, so `max` measures what will be stored and "   " counts as empty. */
    protected function prepareForValidation(): void
    {
        $this->merge(['name' => trim((string) $this->input('name', ''))]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
        ];
    }

    /**
     * Refuse an eleventh device, as a message on the name field — the one place the dialog shows.
     *
     * A ceiling rather than a quota anybody will meet: a household has a handful of devices, and the
     * bound is on what a stolen session could leave behind.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->user()->scrobbleTokens()->count() >= ScrobbleToken::MAX_PER_USER) {
                    $validator->errors()->add('name', __('validation.scrobble_token_limit', ['max' => ScrobbleToken::MAX_PER_USER]));
                }
            },
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => __('validation.attributes.device_name')];
    }
}
