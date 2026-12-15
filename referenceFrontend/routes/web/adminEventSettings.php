<?php

/*
 * The admin's Event settings page (docs/design.md ADM-21, EVT-7, EVT-47): in its part Defaults, the
 * organization's registration and cancellation deadlines, whether a course's classes ask their attendees for
 * a review and what happens when a seat frees, which every course, class and event follows unless its own
 * form sets its own; in its part Every class and event, the settings no course or event changes, a card
 * each. Each card's Save sends each setting changed and asks a reauthentication. The menu entry is
 * App\Providers\AdminEventSettingsServiceProvider's.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Events\EventSettings\SaveEventReviews;
use App\Http\Controllers\Admin\Events\EventSettings\SaveEventSettingCard;
use App\Http\Controllers\Admin\Events\EventSettings\SaveEventTerms;
use App\Http\Controllers\Admin\Events\EventSettings\ShowEventSettings;
use App\Http\Middleware\RequireSignIn;
use App\Support\Admin\Events\EventSettingCards;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/eventSettings')->middleware(RequireSignIn::ALIAS)->name('admin.eventSettings.')->group(function (): void {
    Route::get('/', ShowEventSettings::class)->name('index');
    Route::post('/terms', SaveEventTerms::class)->name('terms');
    Route::post('/reviews', SaveEventReviews::class)->name('reviews');
    Route::post('/cards/{card}', SaveEventSettingCard::class)->whereIn('card', array_keys(EventSettingCards::CARDS))->name('card');
});
