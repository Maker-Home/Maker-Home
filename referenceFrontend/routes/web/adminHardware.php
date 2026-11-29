<?php

/*
 * The admin screen of the hardware (docs/design.md D38, R586, R519, R576, HW-4, ADM-16): the Hardware page;
 * adding a piece; a piece's page, which is its form (its name, where it is, what it reads and what it shows),
 * saved by its Save; from that page, setting it up, which makes its key and shows it once; replacing its key
 * and revoking it; putting it in a demonstration and taking it out; unlocking a door or a tool by hand, from here or the admin home, and locking it (HW-16); retiring it; and its releases, uploaded and deleted, and the update of one piece or of all (HW-15). App\Providers\AdminHardwareServiceProvider adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Hardware\AddHardware;
use App\Http\Controllers\Admin\Hardware\ChangeHardware;
use App\Http\Controllers\Admin\Hardware\DeleteHardwareRelease;
use App\Http\Controllers\Admin\Hardware\EndDemonstration;
use App\Http\Controllers\Admin\Hardware\ListHardware;
use App\Http\Controllers\Admin\Hardware\Lock;
use App\Http\Controllers\Admin\Hardware\ReplaceHardwareKey;
use App\Http\Controllers\Admin\Hardware\RetireHardware;
use App\Http\Controllers\Admin\Hardware\RevokeHardwareKey;
use App\Http\Controllers\Admin\Hardware\SetUpHardwareKey;
use App\Http\Controllers\Admin\Hardware\ShowAddHardware;
use App\Http\Controllers\Admin\Hardware\ShowHardware;
use App\Http\Controllers\Admin\Hardware\ShowRevokeHardwareKey;
use App\Http\Controllers\Admin\Hardware\ShowStartDemonstration;
use App\Http\Controllers\Admin\Hardware\ShowUnlock;
use App\Http\Controllers\Admin\Hardware\ShowUpdateAllHardware;
use App\Http\Controllers\Admin\Hardware\ShowUpdateHardware;
use App\Http\Controllers\Admin\Hardware\ShowUploadHardwareRelease;
use App\Http\Controllers\Admin\Hardware\StartDemonstration;
use App\Http\Controllers\Admin\Hardware\Unlock;
use App\Http\Controllers\Admin\Hardware\UpdateAllHardware;
use App\Http\Controllers\Admin\Hardware\UpdateHardware;
use App\Http\Controllers\Admin\Hardware\UploadHardwareRelease;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/hardware')->middleware(RequireSignIn::ALIAS)->name('admin.hardware.')->group(function () use ($id): void {
    Route::get('/', ListHardware::class)->name('index');
    Route::get('/new', ShowAddHardware::class)->name('new');
    Route::post('/', AddHardware::class)->name('add');
    Route::get('/releases/new', ShowUploadHardwareRelease::class)->name('releases.new');
    Route::post('/releases', UploadHardwareRelease::class)->name('upload');
    Route::delete('/releases/{hardwareReleaseId}', DeleteHardwareRelease::class)->where('hardwareReleaseId', $id)->name('deleteRelease');
    Route::get('/unlock', ShowUnlock::class)->name('unlockForm');
    Route::post('/unlock', Unlock::class)->name('unlock');
    Route::get('/updates', ShowUpdateAllHardware::class)->name('updateAll');
    Route::post('/updates', UpdateAllHardware::class)->name('orderAll');
    Route::get('/{hardwareId}', ShowHardware::class)->where('hardwareId', $id)->name('show');
    Route::delete('/{hardwareId}', RetireHardware::class)->where('hardwareId', $id)->name('retire');
    Route::post('/{hardwareId}/key', SetUpHardwareKey::class)->where('hardwareId', $id)->name('setUp');
    Route::post('/{hardwareId}/keys/{integrationKeyId}/replacements', ReplaceHardwareKey::class)->where(['hardwareId' => $id, 'integrationKeyId' => $id])->name('replaceKey');
    Route::get('/{hardwareId}/keys/{integrationKeyId}/revoke', ShowRevokeHardwareKey::class)->where(['hardwareId' => $id, 'integrationKeyId' => $id])->name('revokeKey');
    Route::delete('/{hardwareId}/keys/{integrationKeyId}', RevokeHardwareKey::class)->where(['hardwareId' => $id, 'integrationKeyId' => $id])->name('revokeKeyNow');
    Route::patch('/{hardwareId}', ChangeHardware::class)->where('hardwareId', $id)->name('change');
    Route::get('/{hardwareId}/demonstration', ShowStartDemonstration::class)->where('hardwareId', $id)->name('demonstration');
    Route::put('/{hardwareId}/demonstration', StartDemonstration::class)->where('hardwareId', $id)->name('demonstrate');
    Route::delete('/{hardwareId}/demonstration', EndDemonstration::class)->where('hardwareId', $id)->name('endDemonstration');
    Route::delete('/{hardwareId}/unlock', Lock::class)->where('hardwareId', $id)->name('lock');
    Route::get('/{hardwareId}/release', ShowUpdateHardware::class)->where('hardwareId', $id)->name('update');
    Route::put('/{hardwareId}/release', UpdateHardware::class)->where('hardwareId', $id)->name('order');
});
