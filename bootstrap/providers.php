<?php

use App\Providers\AppServiceProvider;
use App\Providers\IsolatedModeServiceProvider;

return [
    // First, so that nothing connects out before the gate is closed.
    IsolatedModeServiceProvider::class,
    AppServiceProvider::class,
];
