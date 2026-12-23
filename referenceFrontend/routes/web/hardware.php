<?php

/*
 * The pages of a browser that is hardware (HW-4, HW-10, HW-11, HW-12, HW-13, AGR-5, AGR-6): the set-up page,
 * open to anyone since the key is the credential; the hardware's own page, which draws the screen of its
 * type; and a check-in tablet's pages, Sign an agreement, the session it is pointed at, and the signing page
 * as the tablet draws it. None asks for a sign-in: every call carries the hardware's key, kept in the
 * session, and never a person's token.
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
