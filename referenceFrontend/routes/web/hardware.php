<?php

/*
 * The pages of a browser that is hardware (docs/design.md HW-13, HW-4, HW-10): the set-up page, where an
 * admin pastes or scans the device's key on the browser, open to anyone since the key is the credential,
 * and the hardware's own page, which draws the screen of the hardware's type. Neither asks for a sign-in, and
 * every call they make for the hardware carries its key and never a person's token
 * (App\Support\Hardware\HardwareApi).
 *
 * A check-in tablet's own pages (docs/design.md HW-11, HW-12, AGR-5, AGR-6): "Sign an agreement" where
 * it is not pointed at a class, with its scan; the screen of the class it is pointed at with its search by
 * name, the scan, the check-in of a name pressed and Sign {title}; that class's "Sign an agreement", with
 * its scan; and the frontend's signing page as the tablet draws it, with its Sign and Cancel, and the mark
 * its script sends when the page becomes hidden. None asks for a sign-in either: the tablet's key, kept
 * in the session, is the caller.
 */

declare(strict_types=1);

use App\Http\Controllers\Hardware\SetUpHardware;
use App\Http\Controllers\Hardware\ShowHardware;
use App\Http\Controllers\Hardware\ShowSetUp;
use App\Http\Controllers\Hardware\Tablet\CancelTabletSigning;
use App\Http\Controllers\Hardware\Tablet\CheckInAtTablet;
use App\Http\Controllers\Hardware\Tablet\MakeTabletSignatureRequest;
use App\Http\Controllers\Hardware\Tablet\MarkTabletSigningHidden;
use App\Http\Controllers\Hardware\Tablet\ScanAtTablet;
use App\Http\Controllers\Hardware\Tablet\ScanToSignAtTablet;
use App\Http\Controllers\Hardware\Tablet\ShowTablet;
use App\Http\Controllers\Hardware\Tablet\ShowTabletAgreements;
use App\Http\Controllers\Hardware\Tablet\ShowTabletSession;
use App\Http\Controllers\Hardware\Tablet\ShowTabletSigning;
use App\Http\Controllers\Hardware\Tablet\SignAtTablet;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

Route::get('/hardware', ShowHardware::class)->name('hardware.show');
Route::get('/hardware/set-up', ShowSetUp::class)->name('hardware.setUp');
Route::post('/hardware/set-up', SetUpHardware::class)->name('hardware.setUp.send');

$id = Ids::PATTERN;

Route::prefix('hardware/tablet')->name('hardware.tablet')->group(function () use ($id): void {
    Route::get('/', ShowTablet::class);
    Route::post('/scan', ScanToSignAtTablet::class)->name('.signScan');
    Route::get('/{sessionId}', ShowTabletSession::class)->where('sessionId', $id)->name('.session');
    Route::post('/{sessionId}', ShowTabletSession::class)->where('sessionId', $id)->name('.search');
    Route::post('/{sessionId}/scan', ScanAtTablet::class)->where('sessionId', $id)->name('.scan');
    Route::get('/{sessionId}/agreements', ShowTabletAgreements::class)->where('sessionId', $id)->name('.agreements');
    Route::post('/{sessionId}/agreements/scan', ScanToSignAtTablet::class)->where('sessionId', $id)->name('.agreements.scan');
    Route::post('/{sessionId}/registrations/{registrationId}/check-in', CheckInAtTablet::class)->where(['sessionId' => $id, 'registrationId' => $id])->name('.checkIn');
    Route::post('/{sessionId}/check-ins/{checkInId}/signature-requests', MakeTabletSignatureRequest::class)->where(['sessionId' => $id, 'checkInId' => $id])->name('.signatureRequests');
});
Route::prefix('hardware/sign/{signatureRequestId}')->where(['signatureRequestId' => $id])->name('hardware.sign')->group(function (): void {
    Route::get('/', ShowTabletSigning::class);
    Route::post('/signature', SignAtTablet::class)->name('.send');
    Route::post('/hidden', MarkTabletSigningHidden::class)->name('.hidden');
    Route::delete('/', CancelTabletSigning::class)->name('.cancel');
});
