<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\BackchannelLogoutController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\OidcController;
use App\Http\Controllers\Auth\SetupController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MyTasksController;
use App\Http\Controllers\NewcomerController;
use App\Http\Controllers\PlanBookingController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\PlanDocumentController;
use App\Http\Controllers\PlanExportController;
use App\Http\Controllers\PlanStageController;
use App\Http\Controllers\PlanTaskController;
use App\Http\Controllers\SuiteBarController;
use App\Http\Controllers\TemplateController;
use App\Http\Controllers\TemplateStageController;
use App\Http\Controllers\TemplateTaskController;
use Illuminate\Support\Facades\Route;

Route::post('/locale/{locale}', LocaleController::class)->name('locale')->whereIn('locale', ['fi', 'en']);

// Single sign-on (see config/oidc.php). Both answer 404 while it is off.
Route::middleware('throttle:sso')->group(function () {
    Route::get('/auth/oidc/login', [OidcController::class, 'login'])->name('oidc.login');
    Route::get('/auth/oidc/callback', [OidcController::class, 'callback'])->name('oidc.callback');
});
// The provider's server calls this: no session, cookies or CSRF token, and no limit by address, which is the same for everybody.
Route::post('/auth/oidc/backchannel-logout', BackchannelLogoutController::class)->name('oidc.backchannel-logout')->withoutMiddleware('web');

// The suite bar for the page's script (see App\Suite\SuiteBar). Signed out, both answer 204 instead of a redirect.
Route::get('/suite-bar', [SuiteBarController::class, 'show'])->name('suite-bar');
Route::post('/suite-bar/messages/{id}/dismiss', [SuiteBarController::class, 'dismiss'])->name('suite-bar.dismiss')
    ->where('id', '[1-9][0-9]{0,17}')->middleware('throttle:30,1');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:login');
    Route::get('/setup', [SetupController::class, 'show'])->name('setup');
    Route::post('/setup', [SetupController::class, 'store'])->middleware('throttle:setup');
});

Route::middleware(['auth', 'auth.session', 'active'])->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::get('/my-tasks', MyTasksController::class)->name('tasks.mine');

    // The new people of Staff Manager and their plans (only with SUITE_NEWCOMERS_URL).
    Route::get('/newcomers', [NewcomerController::class, 'index'])->name('newcomers.index');
    Route::get('/newcomers/count', [NewcomerController::class, 'count'])->name('newcomers.count');
    Route::post('/newcomers/connect', [NewcomerController::class, 'connect'])->name('newcomers.connect');

    // Plans: access to each plan is checked by PlanPolicy and PlanTaskPolicy.
    Route::resource('plans', PlanController::class);
    Route::controller(PlanController::class)->prefix('/plans/{plan}')->name('plans.')->group(function () {
        Route::post('/templates', 'addTemplate')->name('add-template');
        Route::post('/archive', 'archive')->name('archive');
        Route::post('/restore', 'restore')->name('restore');
    });
    Route::get('/plans/{plan}/report', [PlanExportController::class, 'report'])->name('plans.report');
    Route::get('/plans/{plan}/data', [PlanExportController::class, 'data'])->name('plans.data');
    // A desk or room from Office Booking for the newcomer's first days (only with SUITE_BOOKING_URL).
    Route::post('/plans/{plan}/bookings', [PlanBookingController::class, 'store'])->name('plans.bookings.store');
    Route::delete('/plan-bookings/{booking}', [PlanBookingController::class, 'destroy'])->name('plan-bookings.destroy');
    // The newcomer's expiring documents in Document Expiry Tracker (only with SUITE_DOCUMENTS_URL). Removing only takes
    // a document off the plan.
    Route::post('/plans/{plan}/documents', [PlanDocumentController::class, 'store'])->name('plans.documents.store')->middleware('throttle:30,1');
    Route::delete('/plan-documents/{document}', [PlanDocumentController::class, 'destroy'])->name('plan-documents.destroy');
    Route::post('/plans/{plan}/stages', [PlanStageController::class, 'store'])->name('plans.stages.store');
    Route::put('/plan-stages/{stage}', [PlanStageController::class, 'update'])->name('plan-stages.update');
    Route::delete('/plan-stages/{stage}', [PlanStageController::class, 'destroy'])->name('plan-stages.destroy');
    Route::get('/plans/{plan}/tasks/create', [PlanTaskController::class, 'create'])->name('plans.tasks.create');
    Route::post('/plans/{plan}/tasks', [PlanTaskController::class, 'store'])->name('plans.tasks.store');
    Route::controller(PlanTaskController::class)->prefix('/tasks/{task}')->name('tasks.')->group(function () {
        Route::get('/edit', 'edit')->name('edit');
        Route::put('/', 'update')->name('update');
        Route::delete('/', 'destroy')->name('destroy');
        Route::post('/complete', 'complete')->name('complete');
        Route::post('/reopen', 'reopen')->name('reopen');
        Route::post('/confirm', 'confirm')->name('confirm');
    });

    Route::middleware('can:manage-templates')->group(function () {
        Route::resource('templates', TemplateController::class);
        Route::post('/templates/{template}/duplicate', [TemplateController::class, 'duplicate'])->name('templates.duplicate');
        Route::post('/templates/{template}/stages', [TemplateStageController::class, 'store'])->name('templates.stages.store');
        Route::put('/template-stages/{stage}', [TemplateStageController::class, 'update'])->name('template-stages.update');
        Route::delete('/template-stages/{stage}', [TemplateStageController::class, 'destroy'])->name('template-stages.destroy');
        Route::post('/template-stages/{stage}/move', [TemplateStageController::class, 'move'])->name('template-stages.move');
        Route::get('/templates/{template}/tasks/create', [TemplateTaskController::class, 'create'])->name('templates.tasks.create');
        Route::post('/templates/{template}/tasks', [TemplateTaskController::class, 'store'])->name('templates.tasks.store');
        Route::get('/template-tasks/{task}/edit', [TemplateTaskController::class, 'edit'])->name('template-tasks.edit');
        Route::put('/template-tasks/{task}', [TemplateTaskController::class, 'update'])->name('template-tasks.update');
        Route::delete('/template-tasks/{task}', [TemplateTaskController::class, 'destroy'])->name('template-tasks.destroy');
    });

    Route::get('/account', [AccountController::class, 'edit'])->name('account');
    Route::put('/account', [AccountController::class, 'update'])->name('account.update');
    Route::put('/account/password', [AccountController::class, 'password'])->name('account.password');
    Route::get('/account/data', [AccountController::class, 'export'])->name('account.data');

    Route::middleware('can:admin')->prefix('/admin')->group(function () {
        Route::resource('users', UserController::class)->except(['show']);
        Route::get('/users/{user}/data', [UserController::class, 'export'])->name('users.data');
        Route::get('/settings', [SettingsController::class, 'edit'])->name('settings');
        Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
    });
});
