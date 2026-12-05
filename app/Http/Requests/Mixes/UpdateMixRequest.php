<?php

namespace App\Http\Requests\Mixes;

use App\Http\Requests\Mixes\Concerns\AuthorizesMixOwnership;
use App\Http\Requests\Mixes\Concerns\ValidatesMix;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate a mix's changed fields — `PUT /mixes/{mix}`, its owner only.
 */
class UpdateMixRequest extends FormRequest
{
    use AuthorizesMixOwnership;
    use ValidatesMix;
}
