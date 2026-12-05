<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Role Command Language Lines
    |--------------------------------------------------------------------------
    |
    | Console output for `app:role` (App\Console\Commands\SetUserRole). The CLI
    | has no request locale, so it uses the app default.
    |
    */

    'invalid' => 'Unknown role. Choose one of: :roles.',
    'unknown_user' => 'No account is called ":name".',
    'unchanged' => '":name" already has the role :role.',
    'changed' => '":name" now has the role :role.',

    'outstanding' => '":name" still has :count live invite; it works until it expires or is withdrawn on their dashboard.|":name" still has :count live invites; they work until they expire or are withdrawn on their dashboard.',

];
