<?php

/*
 * Isolated mode (see App\Support\IsolatedMode): with ISOLATED_MODE=true the application opens no outbound connection
 * of any kind, whatever the other settings say. The environment is read only here, so that a cached configuration works.
 */
return [
    // true or false. Anything else stops the application at start-up.
    'mode' => env('ISOLATED_MODE', false),

    // The names of the settings that isolated mode ignores. Filled in at start-up; not a setting.
    'ignored' => null,
];
