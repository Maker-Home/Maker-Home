<?php

/*
 * The admin's screens for the switch of billing from the source to this system (docs/design.md MIG-14 to
 * MIG-17, MIG-28): the Billing switch page, with its tabs of memberships and of storage billed at the
 * store, a membership's member refreshed from the source, a membership switched or handed back, and a
 * holding of storage switched; and the Shadow billing page, which sets each term the source still bills
 * beside what this system would have charged.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\BillingSwitch\ListBillerSwitches;
use App\Http\Controllers\Admin\BillingSwitch\ListShadowCharges;
use App\Http\Controllers\Admin\BillingSwitch\ListStorageAtTheStore;
use App\Http\Controllers\Admin\BillingSwitch\RefreshSwitchMember;
use App\Http\Controllers\Admin\BillingSwitch\SwitchMembershipBiller;
use App\Http\Controllers\Admin\BillingSwitch\SwitchStorageBiller;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/billing-switch')->middleware(RequireSignIn::ALIAS)->name('admin.billingSwitch.')->group(function () use ($id): void {
    Route::get('/', ListBillerSwitches::class)->name('index');
    Route::get('/storage', ListStorageAtTheStore::class)->name('storage');
    Route::post('/people/{personId}/import-refresh', RefreshSwitchMember::class)->where('personId', $id)->name('refresh');
    Route::put('/memberships/{membershipId}/biller', SwitchMembershipBiller::class)->where('membershipId', $id)->name('membershipBiller');
    Route::put('/recurring-items/{recurringItemId}/biller', SwitchStorageBiller::class)->where('recurringItemId', $id)->name('storageBiller');
    Route::get('/shadow-billing', ListShadowCharges::class)->name('shadowBilling');
});
