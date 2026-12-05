<?php

namespace Database\Factories;

use App\Enums\MixSort;
use App\Models\Mix;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Mixes for tests and seeds.
 *
 * @extends Factory<Mix>
 */
class MixFactory extends Factory
{
    /**
     * A mix with no rules — the whole library, fifty songs, in a random order. The plainest
     * mix there is, so a test states only the rules it is about.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            // unique() guards the (user_id, name) composite where a test creates several.
            'name' => ucfirst(fake()->unique()->words(2, true)),
            'description' => null,
            'rules' => [],
            'sort' => MixSort::Random,
            'size' => 50,
        ];
    }
}
