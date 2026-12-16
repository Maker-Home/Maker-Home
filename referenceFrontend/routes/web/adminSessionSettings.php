<?php

/*
 * The admin's Session settings page (docs/design.md ADM-21, EVT-7, EVT-31, EVT-47), in two tabs, each a page
 * of its own address and one form with one Save: Defaults, what every program and session follows unless
 * its own form sets its own, and Every program and session, the settings none changes on its own page. A tab's Save
 * sends each setting changed and asks a reauthentication. The menu entry is
 * App\Providers\AdminSessionSettingsServiceProvider's.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Sessions\SessionSettings\SaveSessionSettings;
use App\Http\Controllers\Admin\Sessions\SessionSettings\ShowSessionSettings;
use App\Http\Middleware\RequireSignIn;
use App\Support\Admin\Sessions\SessionSettingCards;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/session-settings')->middleware(RequireSignIn::ALIAS)->name('admin.sessionSettings.')->group(function (): void {
    Route::get('/', ShowSessionSettings::class)->defaults('tab', SessionSettingCards::DEFAULTS)->name('index');
    Route::get('/every-session', ShowSessionSettings::class)->defaults('tab', SessionSettingCards::EVERY_SESSION)->name('everySession');
    Route::post('/', SaveSessionSettings::class)->defaults('tab', SessionSettingCards::DEFAULTS)->name('save');
    Route::post('/every-session', SaveSessionSettings::class)->defaults('tab', SessionSettingCards::EVERY_SESSION)->name('everySession.save');
});
