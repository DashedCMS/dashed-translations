<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Wachtrij voor de DeepL-aanroepen
    |--------------------------------------------------------------------------
    |
    | Alleen `TranslateString` (de jobs die DeepL aanroepen) gaat naar deze
    | wachtrij; het databasewerk (strings uitlezen, terugschrijven) blijft op
    | `default`. Er moet een Horizon-supervisor (of queue:work) op draaien, zie
    | docs/claude/vertaalqueue.md in de root van het CMS.
    |
    | Leeg of null betekent de standaardwachtrij: de terugval voor een project
    | dat nog geen worker voor deze wachtrij heeft.
    */
    'queue' => env('DASHED_TRANSLATIONS_QUEUE', 'translations'),

    'deepl' => [
        /*
        | Hoeveel DeepL-aanroepen er per minuut starten, voor het hele project.
        | 0 zet de begrenzing uit. Wat boven de grens komt gaat terug in de
        | wachtrij zonder een poging te kosten.
        */
        'per_minute' => (int) env('DASHED_TRANSLATIONS_DEEPL_PER_MINUTE', 60),

        /*
        | Zodra DeepL "Too many requests" geeft gaat de hele limiter zo veel
        | seconden dicht, in plaats van dat elke job zelf wacht. 0 = uit.
        */
        'breaker_seconds' => (int) env('DASHED_TRANSLATIONS_DEEPL_BREAKER_SECONDS', 60),

        /*
        | Een tegengehouden job komt na de wachttijd plus een willekeurige
        | spreiding van 0 tot dit aantal seconden terug, zodat een achterstand
        | van duizenden jobs niet allemaal tegelijk wakker wordt.
        */
        'release_spread_seconds' => (int) env('DASHED_TRANSLATIONS_DEEPL_RELEASE_SPREAD', 60),

        /*
        | Hoe lang een vertaaljob in totaal mag blijven terugkomen voordat hij
        | als mislukt telt. Het aantal pogingen telt niet mee voor wachten op
        | de limiter, alleen deze tijd.
        */
        'retry_hours' => (int) env('DASHED_TRANSLATIONS_RETRY_HOURS', 48),
    ],
];
