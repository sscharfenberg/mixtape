<?php

namespace App\Http\Requests\Mixes;

use App\Http\Requests\Mixes\Concerns\ValidatesMix;
use App\Models\Mix;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate the fields of a new mix — `POST /mixes`. Anybody signed in may keep mixes, so there
 * is nothing to authorize.
 */
class StoreMixRequest extends FormRequest
{
    use ValidatesMix;

    /** Creating, so there is no mix yet for the name's `unique` to ignore. */
    protected function editedMix(): ?Mix
    {
        return null;
    }
}
