<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Mix Language Lines
    |--------------------------------------------------------------------------
    |
    | Validation for the mix form (ValidatesMix), as inline messages for the reason
    | playlist.php gives: validation.php's `custom` block is keyed by attribute alone, and
    | `name` there is an account's username. The keys are flat, which is what the inline
    | lookup matches on.
    |
    */

    'validation' => [
        'name.required' => 'Please give the mix a name.',
        'name.max' => 'The name may not be longer than :max characters.',
        'name.unique' => 'You already have a mix with this name.',
        'description.max' => 'The description may not be longer than :max characters.',
        'sort.required' => 'Please choose which songs the mix keeps.',
        'sort.enum' => 'Unknown order.',
        'size.required' => 'Please say how many songs the mix may hold.',
        'size.integer' => 'The number of songs must be a whole number.',
        'size.between' => 'A mix holds between :min and :max songs.',
        'rules.array' => 'Unknown rule.',
        'rules.genres.max' => 'A mix can name at most :max genres.',
        'rules.genres.*.exists' => 'One of the genres no longer exists.',
        'rules.genres.*.uuid' => 'One of the genres no longer exists.',
        'rules.genres.*.distinct' => 'A genre is named twice.',
        'rules.artists.max' => 'A mix can name at most :max artists.',
        'rules.artists.*.exists' => 'One of the artists no longer exists.',
        'rules.artists.*.uuid' => 'One of the artists no longer exists.',
        'rules.artists.*.distinct' => 'An artist is named twice.',
        'rules.yearFrom.integer' => 'Please enter a year.',
        'rules.yearFrom.between' => 'Please enter a year between :min and :max.',
        'rules.yearTo.integer' => 'Please enter a year.',
        'rules.yearTo.between' => 'Please enter a year between :min and :max.',
        'rules.yearTo.order' => 'The last year must not be before the first.',
        'rules.minStars.integer' => 'Please choose between one and five stars.',
        'rules.minStars.between' => 'Please choose between one and five stars.',
        'rules.minPlays.integer' => 'Please enter a whole number.',
        'rules.minPlays.between' => 'Please enter a number between :min and :max.',
        'rules.notPlayedDays.integer' => 'Please enter a whole number of days.',
        'rules.notPlayedDays.between' => 'Please enter between :min and :max days.',
        'rules.addedDays.integer' => 'Please enter a whole number of days.',
        'rules.addedDays.between' => 'Please enter between :min and :max days.',
    ],

    'attributes' => [
        'name' => 'name',
        'description' => 'description',
        'sort' => 'order',
        'size' => 'number of songs',
    ],

];
