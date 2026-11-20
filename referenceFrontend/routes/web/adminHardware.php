<?php

/*
 * The admin screen of the hardware (docs/design.md D38, R586, R519, R576): the Hardware page; adding a
 * piece and showing its set-up code; making a new code; what a piece shows; putting it in a
 * demonstration and taking it out; moving it; what it reads; revoking it and retiring it. App\Providers\AdminHardwareServiceProvider
 * adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Hardware\AddHardware;
use App\Http\Controllers\Admin\Hardware\ChangeScreen;
use App\Http\Controllers\Admin\Hardware\EndDemonstration;
use App\Http\Controllers\Admin\Hardware\ListHardware;
use App\Http\Controllers\Admin\Hardware\MoveHardware;
use App\Http\Controllers\Admin\Hardware\RetireHardware;
use App\Http\Controllers\Admin\Hardware\RevokeHardware;
use App\Http\Controllers\Admin\Hardware\SetCredentialTypes;
use App\Http\Controllers\Admin\Hardware\ShowAddHardware;
use App\Http\Controllers\Admin\Hardware\ShowChangeScreen;
use App\Http\Controllers\Admin\Hardware\ShowMoveHardware;
use App\Http\Controllers\Admin\Hardware\ShowSetCredentialTypes;
use App\Http\Controllers\Admin\Hardware\ShowStartDemonstration;
use App\Http\Controllers\Admin\Hardware\StartDemonstration;
use App\Http\Controllers\Admin\Hardware\StartSetUp;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/hardware')->middleware(RequireSignIn::ALIAS)->name('admin.hardware.')->group(function () use ($id): void {
    Route::get('/', ListHardware::class)->name('index');
    Route::get('/new', ShowAddHardware::class)->name('new');
    Route::post('/', AddHardware::class)->name('add');
    Route::delete('/{hardwareId}', RetireHardware::class)->where('hardwareId', $id)->name('retire');
    Route::post('/{hardwareId}/setUps', StartSetUp::class)->where('hardwareId', $id)->name('setUp');
    Route::delete('/{hardwareId}/key', RevokeHardware::class)->where('hardwareId', $id)->name('revoke');
    Route::get('/{hardwareId}/location', ShowMoveHardware::class)->where('hardwareId', $id)->name('move');
    Route::put('/{hardwareId}/location', MoveHardware::class)->where('hardwareId', $id)->name('locate');
    Route::get('/{hardwareId}/credentialTypes', ShowSetCredentialTypes::class)->where('hardwareId', $id)->name('credentialTypes');
    Route::put('/{hardwareId}/credentialTypes', SetCredentialTypes::class)->where('hardwareId', $id)->name('setCredentialTypes');
    Route::get('/{hardwareId}/screen', ShowChangeScreen::class)->where('hardwareId', $id)->name('screen');
    Route::put('/{hardwareId}/screen', ChangeScreen::class)->where('hardwareId', $id)->name('changeScreen');
    Route::get('/{hardwareId}/demonstration', ShowStartDemonstration::class)->where('hardwareId', $id)->name('demonstration');
    Route::put('/{hardwareId}/demonstration', StartDemonstration::class)->where('hardwareId', $id)->name('demonstrate');
    Route::delete('/{hardwareId}/demonstration', EndDemonstration::class)->where('hardwareId', $id)->name('endDemonstration');
});
