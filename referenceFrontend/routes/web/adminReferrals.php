<?php

/*
 * The admin's list of referrals (docs/design.md REF-1 to REF-4): every referral, filtered by status and by
 * the member who referred. App\Providers\AdminReferralsServiceProvider adds it to the menu.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Referrals\ListReferrals;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::get('/admin/referrals', ListReferrals::class)->middleware(RequireSignIn::ALIAS)->name('admin.referrals');
