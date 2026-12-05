<?php

namespace App\Http\Requests\Mixes;

use App\Http\Requests\Mixes\Concerns\AuthorizesMixOwnership;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Guard a mix's own page — `GET /mixes/{mix}`, its owner only.
 */
class ShowMixRequest extends FormRequest
{
    use AuthorizesMixOwnership;
}
