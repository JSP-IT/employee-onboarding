<?php

return [
    'role' => [
        'employee' => 'Työntekijä',
        'supervisor' => 'Esihenkilö',
        'admin' => 'Ylläpitäjä',
    ],
    'role_description' => [
        'employee' => 'Näkee oman perehdytyssuunnitelmansa ja itselleen osoitetut tehtävät, kuittaa tehtävänsä tehdyiksi ja vahvistaa suoritukset.',
        'supervisor' => 'Lisäksi hallinnoi pohjia, luo perehdytyssuunnitelmia sekä seuraa ja muokkaa niitä suunnitelmia, joiden esihenkilö hän on.',
        'admin' => 'Lisäksi näkee kaikki suunnitelmat, hallinnoi käyttäjiä ja asetuksia sekä vie ja poistaa pysyvästi henkilötietoja.',
    ],
    'kind' => [
        'task' => 'Tehtävä',
        'training' => 'Koulutus',
        'session' => 'Perehdytystilaisuus',
    ],
    'responsible' => [
        'employee' => 'Uusi työntekijä',
        'supervisor' => 'Esihenkilö',
        'user' => 'Nimetty henkilö',
    ],
    'plan_status' => [
        'active' => 'Käynnissä',
        'completed' => 'Valmis',
        'archived' => 'Arkistoitu',
    ],
    'task_status' => [
        'overdue' => 'Myöhässä',
        'due_soon' => 'Erääntyy pian',
        'open' => 'Avoin',
        'awaiting_confirmation' => 'Odottaa vahvistusta',
        'done' => 'Tehty',
    ],
];
