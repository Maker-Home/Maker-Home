<?php

/*
 * The admin's follow-up of failed payments and of requests to save a payment method (docs/design.md
 * PAY-21 to PAY-26, PAY-49, MIG-5): one case of a failed payment, closed with a reason, and the requests
 * to save a payment method, listed, started and reminded.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Money\MethodRequests\ListMethodRequests;
use App\Http\Controllers\Admin\Money\MethodRequests\SendMethodRequestReminder;
use App\Http\Controllers\Admin\Money\MethodRequests\ShowStartMethodRequests;
use App\Http\Controllers\Admin\Money\MethodRequests\StartMethodRequests;
use App\Http\Controllers\Admin\Money\Recovery\CloseRecoveryCase;
use App\Http\Controllers\Admin\Money\Recovery\ShowCloseRecoveryCase;
use App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function () use ($id): void {
    Route::get('/recoveryCases/{recoveryCaseId}', ShowRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.show');
    Route::get('/recoveryCases/{recoveryCaseId}/close', ShowCloseRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.close');
    Route::post('/recoveryCases/{recoveryCaseId}/closure', CloseRecoveryCase::class)->where('recoveryCaseId', $id)->name('recoveryCases.closure');
    Route::get('/methodRequests', ListMethodRequests::class)->name('methodRequests.index');
    Route::get('/methodRequests/new', ShowStartMethodRequests::class)->name('methodRequests.create');
    Route::post('/methodRequests', StartMethodRequests::class)->name('methodRequests.start');
    Route::post('/methodRequests/{methodRequestId}/reminders', SendMethodRequestReminder::class)->where('methodRequestId', $id)->name('methodRequests.remind');
});
