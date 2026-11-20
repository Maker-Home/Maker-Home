<?php

/*
 * The check-in tablets of an event, on the admins' page of it (App\Http\Controllers\Admin\Events\ShowEvent,
 * docs/design.md HW-11): Point here and Release, on the card "Check-in tablets", each landing back on the
 * event's page. Each is behind the sign-in door, and the API says who may.
 */

declare(strict_types=1);

use App\Http\Controllers\Hardware\Tablet\PointCheckInTablet;
use App\Http\Controllers\Hardware\Tablet\ReleaseCheckInTablet;
use App\Http\Middleware\RequireSignIn;
use App\Services\Events\CheckInTabletsCard;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/events/{eventId}/checkInTablets')->middleware(RequireSignIn::ALIAS)->name('admin.events.checkInTablets.')->group(function () use ($id): void {
    Route::put('/{hardwareId}', PointCheckInTablet::class)->where(['eventId' => $id, 'hardwareId' => $id])->defaults(CheckInTabletsCard::BACK_TO, 'admin.events.show')->name('point');
    Route::delete('/{hardwareId}', ReleaseCheckInTablet::class)->where(['eventId' => $id, 'hardwareId' => $id])->defaults(CheckInTabletsCard::BACK_TO, 'admin.events.show')->name('release');
});
