<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Mix Language Lines
    |--------------------------------------------------------------------------
    |
    | Validierung des Mix-Formulars (ValidatesMix), als Inline-Meldungen aus dem Grund, den
    | playlist.php nennt: Der `custom`-Block in validation.php ist nur nach Attribut
    | geschlüsselt, und `name` ist dort der Benutzername eines Kontos. Die Schlüssel sind
    | flach, weil die Inline-Suche genau darauf passt.
    |
    */

    'validation' => [
        'name.required' => 'Bitte gib dem Mix einen Namen.',
        'name.max' => 'Der Name darf höchstens :max Zeichen lang sein.',
        'name.unique' => 'Du hast schon einen Mix mit diesem Namen.',
        'description.max' => 'Die Beschreibung darf höchstens :max Zeichen lang sein.',
        'sort.required' => 'Bitte wähle, welche Songs der Mix behält.',
        'sort.enum' => 'Unbekannte Reihenfolge.',
        'size.required' => 'Bitte gib an, wie viele Songs der Mix enthalten darf.',
        'size.integer' => 'Die Anzahl der Songs muss eine ganze Zahl sein.',
        'size.between' => 'Ein Mix enthält zwischen :min und :max Songs.',
        'rules.array' => 'Unbekannte Regel.',
        'rules.genres.max' => 'Ein Mix kann höchstens :max Genres nennen.',
        'rules.genres.*.exists' => 'Eines der Genres gibt es nicht mehr.',
        'rules.genres.*.uuid' => 'Eines der Genres gibt es nicht mehr.',
        'rules.genres.*.distinct' => 'Ein Genre ist doppelt genannt.',
        'rules.artists.max' => 'Ein Mix kann höchstens :max Künstler nennen.',
        'rules.artists.*.exists' => 'Einen der Künstler gibt es nicht mehr.',
        'rules.artists.*.uuid' => 'Einen der Künstler gibt es nicht mehr.',
        'rules.artists.*.distinct' => 'Ein Künstler ist doppelt genannt.',
        'rules.yearFrom.integer' => 'Bitte gib ein Jahr ein.',
        'rules.yearFrom.between' => 'Bitte gib ein Jahr zwischen :min und :max ein.',
        'rules.yearTo.integer' => 'Bitte gib ein Jahr ein.',
        'rules.yearTo.between' => 'Bitte gib ein Jahr zwischen :min und :max ein.',
        'rules.yearTo.order' => 'Das letzte Jahr darf nicht vor dem ersten liegen.',
        'rules.minStars.integer' => 'Bitte wähle zwischen einem und fünf Sternen.',
        'rules.minStars.between' => 'Bitte wähle zwischen einem und fünf Sternen.',
        'rules.minPlays.integer' => 'Bitte gib eine ganze Zahl ein.',
        'rules.minPlays.between' => 'Bitte gib eine Zahl zwischen :min und :max ein.',
        'rules.notPlayedDays.integer' => 'Bitte gib eine ganze Zahl von Tagen ein.',
        'rules.notPlayedDays.between' => 'Bitte gib zwischen :min und :max Tage ein.',
        'rules.addedDays.integer' => 'Bitte gib eine ganze Zahl von Tagen ein.',
        'rules.addedDays.between' => 'Bitte gib zwischen :min und :max Tage ein.',
    ],

    'attributes' => [
        'name' => 'Name',
        'description' => 'Beschreibung',
        'sort' => 'Reihenfolge',
        'size' => 'Anzahl der Songs',
    ],

];
