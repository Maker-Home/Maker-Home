<?php

/*
 * The admin's Event settings page (docs/design.md ADM-21, EVT-7, EVT-31, EVT-47), in two tabs, each a page
 * of its own address and one form with one Save: Defaults, what every program, class and event follows unless
 * its own form sets its own, and Every class and event, the settings no program or session changes. A tab's Save
 * sends each setting changed and asks a reauthentication. The menu entry is
 * App\Providers\AdminEventSettingsServiceProvider's.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Sessions\EventSettings\SaveEventSettings;
use App\Http\Controllers\Admin\Sessions\EventSettings\ShowEventSettings;
use App\Http\Middleware\RequireSignIn;
use App\Support\Admin\Sessions\EventSettingCards;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/eventSettings')->middleware(RequireSignIn::ALIAS)->name('admin.eventSettings.')->group(function (): void {
    Route::get('/', ShowEventSettings::class)->defaults('tab', EventSettingCards::DEFAULTS)->name('index');
    Route::get('/everyEvent', ShowEventSettings::class)->defaults('tab', EventSettingCards::EVERY_EVENT)->name('everyEvent');
    Route::post('/', SaveEventSettings::class)->defaults('tab', EventSettingCards::DEFAULTS)->name('save');
    Route::post('/everyEvent', SaveEventSettings::class)->defaults('tab', EventSettingCards::EVERY_EVENT)->name('everyEvent.save');
});
