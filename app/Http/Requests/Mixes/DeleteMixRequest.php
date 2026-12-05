<?php

namespace App\Http\Requests\Mixes;

use App\Http\Requests\Mixes\Concerns\AuthorizesMixOwnership;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Guard deleting a mix — `DELETE /mixes/{mix}`, its owner only.
 */
class DeleteMixRequest extends FormRequest
{
    use AuthorizesMixOwnership;
}
