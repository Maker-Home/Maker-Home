<?php

/*
 * The admin's follow-up of failed payments (docs/design.md PAY-21 to PAY-26, PAY-35): the payments board,
 * one case of a failed payment with its notes and the form that adds one, a contact logged, a reminder, a
 * hold and its release, its membership's grace extended and the extension removed, and closed with a reason.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Money\Recovery\AddRecoveryCaseNote;
use App\Http\Controllers\Admin\Money\Recovery\ClearGraceExtension;
use App\Http\Controllers\Admin\Money\Recovery\CloseRecoveryCase;
use App\Http\Controllers\Admin\Money\Recovery\ExtendGrace;
use App\Http\Controllers\Admin\Money\Recovery\HoldRecoveryCase;
use App\Http\Controllers\Admin\Money\Recovery\ListRecoveryCases;
use App\Http\Controllers\Admin\Money\Recovery\ReleaseRecoveryCase;
use App\Http\Controllers\Admin\Money\Recovery\SendRecoveryCaseReminder;
use App\Http\Controllers\Admin\Money\Recovery\ShowAddRecoveryCaseNote;
use App\Http\Controllers\Admin\Money\Recovery\ShowCloseRecoveryCase;
use App\Http\Controllers\Admin\Money\Recovery\ShowExtendGrace;
use App\Http\Controllers\Admin\Money\Recovery\ShowHoldRecoveryCase;
use App\Http\Controllers\Admin\Money\Recovery\ShowLogContact;
use App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function () use ($id): void {
    Route::get('/recoveryCases', ListRecoveryCases::class)->name('recoveryCases.index');
    Route::get('/recoveryCases/{recoveryCaseId}', ShowRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.show');
    Route::get('/recoveryCases/{recoveryCaseId}/close', ShowCloseRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.close');
    Route::post('/recoveryCases/{recoveryCaseId}/closure', CloseRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.closure');
    Route::get('/recoveryCases/{recoveryCaseId}/contact', ShowLogContact::class)->where('recoveryCaseId', $id)->name('recoveryCases.contact');
    Route::get('/recoveryCases/{recoveryCaseId}/note', ShowAddRecoveryCaseNote::class)->where('recoveryCaseId', $id)->name('recoveryCases.note');
    Route::post('/recoveryCases/{recoveryCaseId}/notes', AddRecoveryCaseNote::class)->where('recoveryCaseId', $id)->name('recoveryCases.notes');
    Route::post('/recoveryCases/{recoveryCaseId}/reminders', SendRecoveryCaseReminder::class)->where('recoveryCaseId', $id)->name('recoveryCases.remind');
    Route::get('/recoveryCases/{recoveryCaseId}/hold', ShowHoldRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.hold');
    Route::put('/recoveryCases/{recoveryCaseId}/hold', HoldRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.putHold');
    Route::delete('/recoveryCases/{recoveryCaseId}/hold', ReleaseRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.release');
    Route::get('/recoveryCases/{recoveryCaseId}/graceExtension', ShowExtendGrace::class)->where('recoveryCaseId', $id)->name('recoveryCases.graceExtension');
    Route::put('/recoveryCases/{recoveryCaseId}/graceExtension', ExtendGrace::class)->where('recoveryCaseId', $id)->name('recoveryCases.putGraceExtension');
    Route::delete('/recoveryCases/{recoveryCaseId}/graceExtension', ClearGraceExtension::class)->where('recoveryCaseId', $id)->name('recoveryCases.clearGraceExtension');
});
