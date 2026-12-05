<?php

namespace App\Http\Requests\Mixes;

use App\Http\Requests\Mixes\Concerns\AuthorizesMixOwnership;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Guard a mix's edit page — `GET /mixes/{mix}/edit`, its owner only.
 */
class EditMixRequest extends FormRequest
{
    use AuthorizesMixOwnership;
}
