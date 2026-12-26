<?php

use App\Http\Controllers\Api\SuiteAgendaController;
use App\Http\Controllers\Api\SuiteDemoController;
use App\Http\Controllers\Api\SuiteFeedController;
use App\Http\Controllers\Api\SuiteNotificationsController;
use App\Http\Controllers\Api\SuiteSummaryController;
use App\Http\Controllers\Api\SuiteTaskController;
use App\Http\Controllers\Api\SuiteTransferController;
use Illuminate\Support\Facades\Route;

// Stateless: no session, cookies or CSRF token. The caller authenticates with a bearer access token.
Route::get('/suite/summary', SuiteSummaryController::class)->name('suite.summary');
Route::get('/suite/feed', SuiteFeedController::class)->name('suite.feed');
Route::get('/suite/agenda', SuiteAgendaController::class)->name('suite.agenda');
Route::get('/suite/notifications', SuiteNotificationsController::class)->name('suite.notifications');
Route::controller(SuiteDemoController::class)->group(function () {
    Route::get('/suite/demo', 'show')->name('suite.demo');
    Route::post('/suite/demo', 'store');
    Route::delete('/suite/demo', 'destroy');
    Route::put('/suite/demo/links', 'links')->name('suite.demo.links');
});
Route::controller(SuiteTaskController::class)->group(function () {
    Route::get('/suite/tasks/targets', 'targets')->name('suite.tasks.targets');
    Route::post('/suite/tasks', 'store')->name('suite.tasks.store');
    Route::get('/suite/tasks', 'status')->name('suite.tasks.status');
});
// Moving to another suite installation. The import takes a large body (see docker/apache.conf).
Route::controller(SuiteTransferController::class)->group(function () {
    Route::get('/suite/export', 'export')->name('suite.export');
    Route::get('/suite/import', 'status')->name('suite.import');
    Route::post('/suite/import', 'import');
});
