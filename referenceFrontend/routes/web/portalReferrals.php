<?php

/*
 * A member's referrals (docs/design.md REF-1, REF-4): the page with their referral link and the referrals
 * they made, and the press "Get my link", which makes their code. Every route passes the sign-in door.
 * App\Providers\PortalReferralsServiceProvider adds the page to the member's menu.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Referrals\GetReferralLink;
use App\Http\Controllers\Portal\Referrals\ShowReferrals;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('portal/referrals')->middleware(RequireSignIn::ALIAS)->name('portal.referrals')->group(function (): void {
    Route::get('/', ShowReferrals::class);
    Route::put('/code', GetReferralLink::class)->name('.code');
});
