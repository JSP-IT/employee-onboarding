<?php

use App\Http\Controllers\Api\SuiteAgendaController;
use App\Http\Controllers\Api\SuiteDemoController;
use App\Http\Controllers\Api\SuiteFeedController;
use App\Http\Controllers\Api\SuiteSummaryController;
use Illuminate\Support\Facades\Route;

// Stateless: no session, cookies or CSRF token. The caller authenticates with a bearer access token.
Route::get('/suite/summary', SuiteSummaryController::class)->name('suite.summary');
Route::get('/suite/feed', SuiteFeedController::class)->name('suite.feed');
Route::get('/suite/agenda', SuiteAgendaController::class)->name('suite.agenda');
Route::controller(SuiteDemoController::class)->group(function () {
    Route::get('/suite/demo', 'show')->name('suite.demo');
    Route::post('/suite/demo', 'store');
    Route::delete('/suite/demo', 'destroy');
});
