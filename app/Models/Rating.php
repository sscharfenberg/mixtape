<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One listener's stars for one song, album or audiobook — see the create_ratings_table migration
 * for the shape and App\Services\Ratings\Ratings for every read and write.
 */
#[Fillable(['user_id', 'track_id', 'collection_id', 'stars'])]
class Rating extends Model
{
    use HasUuids;

    /** The fewest and the most stars a rating can carry — the request rule and the CHECK agree. */
    public const int MIN_STARS = 1;

    public const int MAX_STARS = 5;

    /** Get the attributes that should be cast. @return array<string, string> */
    protected function casts(): array
    {
        return ['stars' => 'integer'];
    }

    /** The listener who gave it. @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
