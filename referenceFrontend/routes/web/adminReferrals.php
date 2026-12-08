<?php

/*
 * The admin's Referrals page (docs/design.md REF-1 to REF-4): the referral program, whose form is a page of its
 * own that its card's Edit opens in a modal, with its Save, and every referral, filtered by status and by the
 * member who referred. App\Providers\AdminReferralsServiceProvider adds it to the menu.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Referrals\ListReferrals;
use App\Http\Controllers\Admin\Referrals\SaveReferralProgram;
use App\Http\Controllers\Admin\Referrals\ShowReferralProgram;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::get('/admin/referrals', ListReferrals::class)->middleware(RequireSignIn::ALIAS)->name('admin.referrals');
Route::get('/admin/referrals/program', ShowReferralProgram::class)->middleware(RequireSignIn::ALIAS)->name('admin.referrals.program');
Route::post('/admin/referrals/program', SaveReferralProgram::class)->middleware(RequireSignIn::ALIAS)->name('admin.referrals.program.save');
