<?php

namespace App\Http\Requests\Playlists;

use App\Http\Requests\Playlists\Concerns\AuthorizesPlaylistAccess;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * "Let this person edit the playlist too" — the body of `POST /playlists/{playlist}/collaborators`,
 * the edit page's "add a person" form (docs/playlists.md → "Editing together").
 *
 * ANY EDITOR MAY ADD ONE, not only the owner: a collaborator may do everything to a playlist but
 * delete it, and naming a further collaborator is one of those things. So the guard is the
 * shared access trait, with its 404 for a stranger.
 *
 * THE PERSON IS NAMED BY THEIR USERNAME — the login name, the one identifier everybody on a
 * family instance already knows of everybody else (an e-mail address is private, an id is
 * meaningless). That makes "no account by that name" an answer this form gives, which tells a
 * signed-in reader whether a username exists. On an invite-only instance where the readers are
 * the owner's family and friends that is the feature working, not a leak; nothing here is
 * reachable without an account.
 *
 * THREE REFUSALS AFTER THE SHAPE, each its own sentence, in `withValidator` because each needs
 * the account the name resolves to: nobody by that name, the playlist's own owner (who is never
 * a collaborator row — ownership is `playlists.user_id`), and somebody already on it.
 */
class AddPlaylistCollaboratorRequest extends FormRequest
{
    use AuthorizesPlaylistAccess;

    /** The account the submitted name resolves to, looked up once for the checks and the controller. */
    private ?User $collaborator = null;

    /**
     * Trim the name before the rules measure it — a pasted "ash " is the account "ash". A
     * non-string passes through untouched for the `string` rule to refuse, so a hand-written
     * array body answers 422 rather than 500 (the rule ValidatesPlaylistMetadata records).
     */
    protected function prepareForValidation(): void
    {
        $name = $this->input('name');

        $this->merge(['name' => is_string($name) ? trim($name) : $name]);
    }

    /**
     * Only the shape; whether it names an account is {@see withValidator}'s. 80 is the
     * registration form's own ceiling on a username, so no longer name can name anybody.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
        ];
    }

    /**
     * The three refusals that need the account itself — run only when the shape passed, so a
     * blank field reports "required" rather than "no such account".
     *
     * The name is matched the way the login matches it: `users.name` carries an ICU
     * case-insensitive collation on Postgres, so "Ash" finds the account "ash" exactly as the
     * login form would (the same lookup `app:role` makes).
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $playlist = $this->editedPlaylist();
            $this->collaborator = User::query()->where('name', (string) $this->input('name'))->first();

            $refusal = match (true) {
                $this->collaborator === null => 'name.unknown',
                $this->collaborator->id === $playlist?->user_id => 'name.owner',
                (bool) $playlist?->collaborators()->whereKey($this->collaborator->id)->exists() => 'name.already',
                default => null,
            };

            if ($refusal !== null) {
                $validator->errors()->add('name', __('playlist.collaborators')[$refusal]);
            }
        });
    }

    /**
     * Messages passed inline for the reason ValidatesPlaylistMetadata::messages records: the
     * `custom` block's `name` entry belongs to the registration form.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return __('playlist.collaborators');
    }

    /** The account to add — set once validation has passed, so the controller never looks it up twice. */
    public function collaborator(): User
    {
        return $this->collaborator ?? User::query()->where('name', (string) $this->input('name'))->firstOrFail();
    }
}
