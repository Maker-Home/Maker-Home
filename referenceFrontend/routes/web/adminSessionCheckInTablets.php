<?php

/*
 * The check-in tablets of a session, on the admins' page of it (App\Http\Controllers\Admin\Sessions\ShowSession,
 * docs/design.md HW-11): Point here and Release, on the card "Check-in tablets", each landing back on the
 * session's page. Each is behind the sign-in door, and the API says who may.
 */

declare(strict_types=1);

use App\Http\Controllers\Hardware\Tablet\PointCheckInTablet;
use App\Http\Controllers\Hardware\Tablet\ReleaseCheckInTablet;
use App\Http\Middleware\RequireSignIn;
use App\Services\Sessions\CheckInTabletsCard;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/sessions/{sessionId}/checkInTablets')->middleware(RequireSignIn::ALIAS)->name('admin.sessions.checkInTablets.')->group(function () use ($id): void {
    Route::put('/{hardwareId}', PointCheckInTablet::class)->where(['sessionId' => $id, 'hardwareId' => $id])->defaults(CheckInTabletsCard::BACK_TO, 'admin.sessions.show')->name('point');
    Route::delete('/{hardwareId}', ReleaseCheckInTablet::class)->where(['sessionId' => $id, 'hardwareId' => $id])->defaults(CheckInTabletsCard::BACK_TO, 'admin.sessions.show')->name('release');
});
