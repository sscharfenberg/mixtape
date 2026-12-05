<?php

declare(strict_types=1);

namespace App\Http\Requests\Invites;

use App\Models\Invite;
use Illuminate\Foundation\Http\FormRequest;

/**
 * "Mint an invite" — the body of `POST /invites`, sent from the dashboard's invites page.
 *
 * WHO MAY IS THE ROLE, and only the role: an admin may mint, a listener may not (403 — the same
 * reasoning as ShowInvitesRequest, there is no row whose existence a refusal could confirm).
 *
 * TWO FIELDS, the same two the console command takes: an optional note saying who it is for, and
 * how many days it lives. The days are capped at Invite::MAX_DAYS here and not at the shell — an
 * open registration link creates accounts, and a browser session is the weaker credential of the
 * two (see the constant).
 */
class StoreInviteRequest extends FormRequest
{
    /** Whether the signed-in reader holds the role that mints invites. */
    public function authorize(): bool
    {
        return $this->user()?->canInvite() === true;
    }

    /**
     * Trim the note and turn an empty one into null BEFORE the rules see it.
     *
     * So `max` measures what will be stored, and a note of three spaces is stored as no note
     * rather than as a blank the list would print as an empty name. `days` falls back to the
     * default when it is absent, which is how the form sends "I did not touch the select".
     */
    protected function prepareForValidation(): void
    {
        $note = $this->input('note');

        // Only a STRING is trimmed: anything else is left exactly as sent, so the `string` rule
        // refuses it with a 422 rather than a cast turning an array into a PHP error and a 500.
        if (is_string($note)) {
            $note = trim($note);
            $note = $note === '' ? null : $note;
        }

        $this->merge([
            'note' => $note,
            // `??`, not input()'s default: ConvertEmptyStringsToNull has already turned a blank
            // `days` into a PRESENT null, which a default would hand straight to `required`.
            'days' => $this->input('days') ?? Invite::LIFETIME_DAYS,
        ]);
    }

    /**
     * The note is free text a person will read, the days a whole number within the ceiling.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'note' => ['nullable', 'string', 'max:255'],
            'days' => ['required', 'integer', 'min:1', 'max:'.Invite::MAX_DAYS],
        ];
    }
}
