<?php

use App\Http\Controllers\Api\SuiteSummaryController;
use Illuminate\Support\Facades\Route;

// Stateless: no session, cookies or CSRF token. The caller authenticates with a bearer access token.
Route::get('/suite/summary', SuiteSummaryController::class)->name('suite.summary');
