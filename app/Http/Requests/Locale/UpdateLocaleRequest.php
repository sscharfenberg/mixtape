<?php

namespace App\Http\Requests\Locale;

use App\Enums\Locale;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The language a reader switches to (`POST /lang/{locale}`), for guests and signed-in readers.
 *
 * THE SUBJECT IS A ROUTE SEGMENT, not a field, so validationData() puts it where the rules can
 * see it; `Locale` is the one list of languages that exist. The language switch posts with
 * `Accept: application/json`, so an unknown code answers the framework's 422 JSON, which the
 * fire-and-forget fetch never reads.
 *
 * No `authorize()`: the route is open to everyone by design, and the controller only ever
 * writes to the caller's own session or account.
 */
class UpdateLocaleRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'locale' => ['required', 'string', Rule::enum(Locale::class)],
        ];
    }

    /**
     * The body plus the `{locale}` segment, so the rules and validated() both carry it.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return [...$this->all(), 'locale' => $this->route('locale')];
    }
}
