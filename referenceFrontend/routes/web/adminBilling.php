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
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.billing.')->group(function () use ($id): void {
    Route::get('/billing/runs', ListBillingRuns::class)->name('runs');
    Route::get('/billing/renewals', ListUpcomingRenewals::class)->name('renewals');
    Route::post('/people/{personId}/billing/memberships/{membershipId}/by-invoice', SetRenewalByInvoice::class)->where(['personId' => $id, 'membershipId' => $id])->name('byInvoice');
    Route::post('/people/{personId}/billing/memberships/{membershipId}/by-saved-method', ClearRenewalByInvoice::class)->where(['personId' => $id, 'membershipId' => $id])->name('bySavedMethod');
    Route::post('/people/{personId}/billing/memberships/{membershipId}/resume', ResumeHeldRenewal::class)->where(['personId' => $id, 'membershipId' => $id])->name('resume');
});
