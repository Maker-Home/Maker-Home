<?php

/*
 * The admin's screens for the switch of billing from the source to this system (docs/design.md MIG-14 to
 * MIG-17): the Shadow billing page, which sets each term the source still bills beside what this system
 * would have charged.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\BillingSwitch\ListShadowCharges;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/billingSwitch')->middleware(RequireSignIn::ALIAS)->name('admin.billingSwitch.')->group(function (): void {
    Route::get('/shadowBilling', ListShadowCharges::class)->name('shadowBilling');
});
