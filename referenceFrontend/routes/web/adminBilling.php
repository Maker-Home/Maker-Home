<?php

/*
 * The admin's billing (docs/design.md PAY-6, PAY-33, MIG-27, R636): what each billing run did, the
 * renewals coming, and one payer's renewals, where a membership is billed by invoice or charged to the
 * saved method again, and a renewal on hold is resumed.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Money\Billing\ClearRenewalByInvoice;
use App\Http\Controllers\Admin\Money\Billing\ListBillingRuns;
use App\Http\Controllers\Admin\Money\Billing\ListUpcomingRenewals;
use App\Http\Controllers\Admin\Money\Billing\ResumeHeldRenewal;
use App\Http\Controllers\Admin\Money\Billing\SetRenewalByInvoice;
use App\Http\Controllers\Admin\Money\Billing\ShowPayerBilling;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.billing.')->group(function () use ($id): void {
    Route::get('/billing/runs', ListBillingRuns::class)->name('runs');
    Route::get('/billing/renewals', ListUpcomingRenewals::class)->name('renewals');
    Route::get('/people/{personId}/billing', ShowPayerBilling::class)->where('personId', $id)->name('payer');
    Route::post('/people/{personId}/billing/memberships/{membershipId}/byInvoice', SetRenewalByInvoice::class)->where(['personId' => $id, 'membershipId' => $id])->name('byInvoice');
    Route::post('/people/{personId}/billing/memberships/{membershipId}/bySavedMethod', ClearRenewalByInvoice::class)->where(['personId' => $id, 'membershipId' => $id])->name('bySavedMethod');
    Route::post('/people/{personId}/billing/memberships/{membershipId}/resume', ResumeHeldRenewal::class)->where(['personId' => $id, 'membershipId' => $id])->name('resume');
});
