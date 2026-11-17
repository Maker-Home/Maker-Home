<?php

/*
 * The admin's follow-up of failed payments and of requests to save a payment method (docs/design.md
 * PAY-21 to PAY-26, PAY-35, PAY-49, MIG-5): the payments board, one case of a failed payment with its
 * notes, a contact logged, a reminder, a hold and its release, closed with a reason, and the requests to
 * save a payment method, listed, started and reminded.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Money\MethodRequests\ListMethodRequests;
use App\Http\Controllers\Admin\Money\MethodRequests\SendMethodRequestReminder;
use App\Http\Controllers\Admin\Money\MethodRequests\ShowStartMethodRequests;
use App\Http\Controllers\Admin\Money\MethodRequests\StartMethodRequests;
use App\Http\Controllers\Admin\Money\Recovery\AddRecoveryCaseNote;
use App\Http\Controllers\Admin\Money\Recovery\CloseRecoveryCase;
use App\Http\Controllers\Admin\Money\Recovery\HoldRecoveryCase;
use App\Http\Controllers\Admin\Money\Recovery\ListRecoveryCases;
use App\Http\Controllers\Admin\Money\Recovery\ReleaseRecoveryCase;
use App\Http\Controllers\Admin\Money\Recovery\SendRecoveryCaseReminder;
use App\Http\Controllers\Admin\Money\Recovery\ShowCloseRecoveryCase;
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
    Route::post('/recoveryCases/{recoveryCaseId}/notes', AddRecoveryCaseNote::class)->where('recoveryCaseId', $id)->name('recoveryCases.notes');
    Route::post('/recoveryCases/{recoveryCaseId}/reminders', SendRecoveryCaseReminder::class)->where('recoveryCaseId', $id)->name('recoveryCases.remind');
    Route::get('/recoveryCases/{recoveryCaseId}/hold', ShowHoldRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.hold');
    Route::put('/recoveryCases/{recoveryCaseId}/hold', HoldRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.putHold');
    Route::delete('/recoveryCases/{recoveryCaseId}/hold', ReleaseRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.release');
    Route::get('/methodRequests', ListMethodRequests::class)->name('methodRequests.index');
    Route::get('/methodRequests/new', ShowStartMethodRequests::class)->name('methodRequests.create');
    Route::post('/methodRequests', StartMethodRequests::class)->name('methodRequests.start');
    Route::post('/methodRequests/{methodRequestId}/reminders', SendMethodRequestReminder::class)->where('methodRequestId', $id)->name('methodRequests.remind');
});
