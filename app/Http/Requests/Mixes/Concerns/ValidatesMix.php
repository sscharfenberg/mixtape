<?php

namespace App\Http\Requests\Mixes\Concerns;

use App\Enums\MixRule;
use App\Enums\MixSort;
use App\Models\Mix;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The fields of a mix — name, blurb, rules, order and size — shared by creating and editing one.
 *
 * Split from ownership along the axis that repeats (CLAUDE.md → FormRequests): the FIELDS are
 * shared by create and update, ownership by update and every other verb on an existing mix.
 *
 * THE RULES COME FROM THE REGISTRY. Each MixRule case brings its own validation, so this trait
 * never names one; a new rule is validated the moment its case exists.
 */
trait ValidatesMix
{
    /**
     * Trim the name and store an empty blurb as null, BEFORE the rules see them — so `unique`
     * and `max` measure what will actually be stored (CLAUDE.md → prepareForValidation).
     */
    protected function prepareForValidation(): void
    {
        $name = $this->input('name');
        $description = $this->input('description');

        $this->merge([
            'name' => is_string($name) ? trim($name) : $name,
            'description' => is_string($description) ? (trim($description) ?: null) : $description,
        ]);
    }

    /**
     * The field rules, plus every MixRule's own.
     *
     * The name is unique among the OWNER'S mixes only, so two listeners may each keep a
     * "Workout" — and among mixes only: a mix and a playlist may share a name, because they
     * are listed apart and opened from different places.
     *
     * `rules` itself is optional and may be empty — a mix with no rules is the whole library.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $editing = $this->editedMix();
        $unique = Rule::unique('mixes', 'name')->where('user_id', $editing->user_id ?? $this->user()->id);

        $rules = [
            'name' => ['required', 'string', 'max:255', $editing === null ? $unique : $unique->ignore($editing->id)],
            'description' => ['nullable', 'string', 'max:1000'],
            'sort' => ['required', Rule::enum(MixSort::class)],
            'size' => ['required', 'integer', 'between:1,'.Mix::MAX_SIZE],
            'rules' => ['nullable', 'array:'.implode(',', array_map(fn (MixRule $rule): string => $rule->value, MixRule::cases()))],
        ];

        foreach (MixRule::cases() as $rule) {
            $rules += $rule->validation();
        }

        return $rules;
    }

    /**
     * The one check that spans two fields: a year range must run forwards. Two years the wrong
     * way round would match nothing and look like an empty library, so it is refused with a
     * sentence on the second field instead.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $from = $this->input('rules.'.MixRule::YearFrom->value);
            $to = $this->input('rules.'.MixRule::YearTo->value);

            if (is_numeric($from) && is_numeric($to) && (int) $from > (int) $to
                && ! $validator->errors()->has('rules.'.MixRule::YearTo->value)) {
                $validator->errors()->add('rules.'.MixRule::YearTo->value, __('mix.validation')['rules.yearTo.order']);
            }
        });
    }

    /**
     * The form's own wording for each refusal, from `lang/<locale>/mix.php` rather than the shared
     * validation catalogue: "A mix can name at most 50 genres" and "One of the genres no longer
     * exists" say what a reader of THIS form did, where the generic lines would talk about "the
     * rules.genres.0 field".
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return __('mix.validation');
    }

    /**
     * What the generic messages call each field — the form's labels, so a fallback line still
     * names the field the reader can see rather than its dotted request key.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return __('mix.attributes');
    }

    /**
     * The validated input as the columns it is stored in, the rules compacted to the ones that
     * are set (MixRule::normalise) — what the controller writes, and nothing it has to tidy.
     *
     * @return array{name: string, description: string|null, sort: string, size: int, rules: array<string, list<string>|int>}
     */
    public function mixAttributes(): array
    {
        $validated = $this->validated();
        $given = $validated['rules'] ?? [];
        $rules = [];

        foreach (MixRule::cases() as $rule) {
            $value = $rule->normalise($given[$rule->value] ?? null);

            if ($value !== null) {
                $rules[$rule->value] = $value;
            }
        }

        return [
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'sort' => $validated['sort'],
            'size' => (int) $validated['size'],
            'rules' => $rules,
        ];
    }

    /** The mix being edited, or null while creating one. */
    abstract protected function editedMix(): ?Mix;
}
