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
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function () use ($id): void {
    Route::get('/recovery-cases', ListRecoveryCases::class)->name('recoveryCases.index');
    Route::get('/recovery-cases/{recoveryCaseId}', ShowRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.show');
    Route::get('/recovery-cases/{recoveryCaseId}/close', ShowCloseRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.close');
    Route::post('/recovery-cases/{recoveryCaseId}/closure', CloseRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.closure');
    Route::get('/recovery-cases/{recoveryCaseId}/contact', ShowLogContact::class)->where('recoveryCaseId', $id)->name('recoveryCases.contact');
    Route::get('/recovery-cases/{recoveryCaseId}/note', ShowAddRecoveryCaseNote::class)->where('recoveryCaseId', $id)->name('recoveryCases.note');
    Route::post('/recovery-cases/{recoveryCaseId}/notes', AddRecoveryCaseNote::class)->where('recoveryCaseId', $id)->name('recoveryCases.notes');
    Route::post('/recovery-cases/{recoveryCaseId}/reminders', SendRecoveryCaseReminder::class)->where('recoveryCaseId', $id)->name('recoveryCases.remind');
    Route::get('/recovery-cases/{recoveryCaseId}/hold', ShowHoldRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.hold');
    Route::put('/recovery-cases/{recoveryCaseId}/hold', HoldRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.putHold');
    Route::delete('/recovery-cases/{recoveryCaseId}/hold', ReleaseRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.release');
    Route::get('/recovery-cases/{recoveryCaseId}/grace-extension', ShowExtendGrace::class)->where('recoveryCaseId', $id)->name('recoveryCases.graceExtension');
    Route::put('/recovery-cases/{recoveryCaseId}/grace-extension', ExtendGrace::class)->where('recoveryCaseId', $id)->name('recoveryCases.putGraceExtension');
    Route::delete('/recovery-cases/{recoveryCaseId}/grace-extension', ClearGraceExtension::class)->where('recoveryCaseId', $id)->name('recoveryCases.clearGraceExtension');
});
