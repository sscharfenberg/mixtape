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

    'invalid' => 'Unbekannte Rolle. Erlaubt sind: :roles.',
    'unknown_user' => 'Es gibt kein Konto namens ":name".',
    'unchanged' => '":name" hat die Rolle :role bereits.',
    'changed' => '":name" hat jetzt die Rolle :role.',

    'outstanding' => '":name" hat noch :count offene Einladung; sie funktioniert, bis sie abläuft oder im Dashboard zurückgezogen wird.|":name" hat noch :count offene Einladungen; sie funktionieren, bis sie ablaufen oder im Dashboard zurückgezogen werden.',

];
