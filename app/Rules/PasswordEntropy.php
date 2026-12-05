<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use ZxcvbnPhp\Zxcvbn;

/**
 * Rejects weak passwords using zxcvbn's real-world strength estimate. zxcvbn
 * scores 0–4 by modelling actual guessing attacks (dictionaries, patterns,
 * l33t, keyboard walks) rather than naive character-class rules; we require **score ≥ 3** ("safely unguessable" against an offline
 * slow-hash attack). The same library backs the live strength meter
 * (App\Http\Controllers\Auth\EntropyController), so the meter and this gate agree.
 *
 * THE LENGTH CAP IS A DENIAL-OF-SERVICE GUARD. zxcvbn's matching is super-linear in the
 * length of its input — measured: 255 characters take about half a second, 600 about six,
 * 1,000 about twenty-five — and this rule runs for guests on `/register` and
 * `/reset-password`, live validation included. Laravel runs every rule on a field unless told
 * to `bail`, so the `max` in `Password::defaults()` (AppServiceProvider) reports an over-long
 * value but does not stop this rule from scoring it. Hence the refusal here, before zxcvbn is
 * asked anything: whatever list of rules this one ends up in, nothing past the cap is scored.
 */
class PasswordEntropy implements ValidationRule
{
    /**
     * The longest password the app accepts, in characters.
     *
     * One number for every place that bounds a password — `Password::defaults()`, this rule and
     * the strength meter's ScorePasswordRequest — so the meter cannot be asked about a password
     * the forms would refuse, and no form can hand zxcvbn more than this.
     */
    public const MAX_LENGTH = 128;

    /**
     * Fail a password zxcvbn scores below 3 — or one too long to be scored at all.
     *
     * An over-long value fails with the framework's own `max` message, which is exactly the
     * line the `Password` rule beside this one produces, so the field shows it once (a message
     * bag keeps a field's messages unique) rather than a strength complaint about a value that
     * was never measured. zxcvbn comes from the container so a test can prove it is not called.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Emptiness / non-strings are reported by the 'required'/'string' rules;
        // don't double up with a strength error here.
        if (! is_string($value) || $value === '') {
            return;
        }

        if (mb_strlen($value) > self::MAX_LENGTH) {
            $fail('validation.max.string')->translate(['max' => self::MAX_LENGTH]);

            return;
        }

        if (app(Zxcvbn::class)->passwordStrength($value)['score'] < 3) {
            $fail(__('rules.password_entropy'));
        }
    }
}
