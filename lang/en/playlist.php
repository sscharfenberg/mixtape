<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Playlist Language Lines
    |--------------------------------------------------------------------------
    |
    | Validation for the "new playlist" form, passed to $request->validate() as
    | INLINE messages rather than added to validation.php's `custom` block. That
    | block is keyed by attribute name alone, and its `name` entry belongs to the
    | username — every auth form in the app posts a `name` and means the login id.
    | Inline messages beat `custom` in the resolver, so these apply here only.
    |
    | The keys are flat ("name.required"), which is what the inline-message lookup
    | matches on; a nested array would silently never be found.
    |
    */

    'validation' => [
        'name.required' => 'Please give the playlist a name.',
        'name.max' => 'The name may not be longer than :max characters.',
        'name.unique' => 'You already have a playlist with this name.',
        'name.unique_shared' => ':owner already has a playlist with this name.',
        'description.max' => 'The description may not be longer than :max characters.',
        'ids.incomplete' => 'The order must contain all of your playlists.',
        'ids.too_many_tracks' => 'That selection holds more tracks than can be added at once.',
        'tracks.incomplete' => 'The order must contain every track in the playlist.',
    ],

    'export' => [
        'format.in' => 'Unknown file format.',
        'encoding.in' => 'Unknown file encoding.',
        'prefix.max' => 'The music path prefix may not be longer than :max characters.',
        'prefix.not_regex' => 'The music path prefix may not contain a line break.',
        'audiobook_prefix.max' => 'The audiobook path prefix may not be longer than :max characters.',
        'audiobook_prefix.not_regex' => 'The audiobook path prefix may not contain a line break.',
    ],

    /*
    | Editing together — the "add a person" form on the edit page. Inline messages rather
    | than validation.php for the reason above: `name` there is an account's username, which
    | is even what this field means — but the failures here are different questions ("is
    | there such an account?", "are they already on it?").
    */
    'collaborators' => [
        'name.required' => "Please enter the person's username.",
        'name.max' => 'A username has at most :max characters.',
        'name.unknown' => 'There is no account with this username.',
        'name.owner' => 'That account already owns this playlist.',
        'name.already' => 'That person already edits this playlist.',
    ],

    'attributes' => [
        'name' => 'name',
        'description' => 'description',
    ],

];
