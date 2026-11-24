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
use App\Http\Controllers\Admin\BillingSwitch\SetMembershipBiller;
use App\Http\Controllers\Admin\BillingSwitch\SetStorageBiller;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22}';

Route::prefix('admin/billingSwitch')->middleware(RequireSignIn::ALIAS)->name('admin.billingSwitch.')->group(function () use ($id): void {
    Route::get('/', ListBillerSwitches::class)->name('index');
    Route::get('/storage', ListStorageAtTheStore::class)->name('storage');
    Route::post('/people/{personId}/importRefresh', RefreshSwitchMember::class)->where('personId', $id)->name('refresh');
    Route::put('/memberships/{membershipId}/switchBiller', SetMembershipBiller::class)->where('membershipId', $id)->name('membershipBiller');
    Route::put('/recurringItems/{recurringItemId}/switchBiller', SetStorageBiller::class)->where('recurringItemId', $id)->name('storageBiller');
    Route::get('/shadowBilling', ListShadowCharges::class)->name('shadowBilling');
});
