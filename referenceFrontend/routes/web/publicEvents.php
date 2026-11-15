<?php

/*
 * One event's own page (App\Http\Controllers\Public\Events\ShowEvent): a page anyone may open, which a
 * line of the calendar opens over the calendar, in the public layout for a visitor and in the member's
 * for a person signed in. An address whose last part cannot be an event's id is no page at all. Beside
 * it, the text of the waiver its panel asks a person to tick, which anyone may read, and, behind the
 * sign-in door, the panel's two forms: registering, and canceling a registration.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Events\CancelFromPanel;
use App\Http\Controllers\Public\Events\RegisterForEvent;
use App\Http\Controllers\Public\Events\ShowEvent;
use App\Http\Controllers\Public\Events\ShowEventWaiver;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::get('/events/{eventId}', ShowEvent::class)->where('eventId', $id)->name('events.event');
Route::get('/events/{eventId}/waiver/{agreementKey}/{versionNumber}', ShowEventWaiver::class)
    ->where(['eventId' => $id, 'agreementKey' => '[a-z][A-Za-z0-9]{0,39}', 'versionNumber' => '[1-9][0-9]{0,8}'])->name('events.waiver');

Route::middleware(RequireSignIn::ALIAS)->group(function () use ($id): void {
    Route::post('/events/{eventId}/registrations', RegisterForEvent::class)->where('eventId', $id)->name('events.register');
    Route::post('/events/{eventId}/registrations/{eventRegistrationId}/cancellation', CancelFromPanel::class)
        ->where(['eventId' => $id, 'eventRegistrationId' => $id])->name('events.cancelRegistration');
});
