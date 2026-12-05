<?php

namespace App\Http\Requests\Mixes;

use App\Http\Requests\Mixes\Concerns\AuthorizesMixOwnership;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Guard reshuffling a mix — `POST /mixes/{mix}/shuffle`, its owner only.
 */
class ShuffleMixRequest extends FormRequest
{
    use AuthorizesMixOwnership;
}
