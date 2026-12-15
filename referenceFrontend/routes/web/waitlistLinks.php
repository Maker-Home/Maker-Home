<?php

/*
 * The pages the link in a waiting list's message opens, for a place joined without signing in
 * (docs/design.md EVT-31, SEC-32): the landing at /waitlist/open, whose query carries the link's secret
 * once, as the server writes the link, which is exchanged and sent on; the place's page, which says where
 * it stands; Take the seat, which opens the purchase of the seat offered; leaving the list, which with an
 * offer declines it; and the page that says a link does not work. No route asks a sign-in: the link's
 * token is the credential, and a call from these pages carries it and never a signed-in person's token.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Waitlist\LeaveWaitlistPlace;
use App\Http\Controllers\Public\Waitlist\OpenWaitlistLink;
use App\Http\Controllers\Public\Waitlist\ShowWaitlistLinkNotWorking;
use App\Http\Controllers\Public\Waitlist\ShowWaitlistPlace;
use App\Http\Controllers\Public\Waitlist\TakeOfferedSeat;
use Illuminate\Support\Facades\Route;

$id = ['sessionWaitlistEntryId' => '[A-Za-z0-9]{22,64}'];

Route::prefix('waitlist')->name('waitlistLinks.')->group(function () use ($id): void {
    Route::get('/open', OpenWaitlistLink::class)->name('open');
    Route::get('/notWorking', ShowWaitlistLinkNotWorking::class)->name('notWorking');
    Route::get('/{sessionWaitlistEntryId}', ShowWaitlistPlace::class)->where($id)->name('show');
    Route::delete('/{sessionWaitlistEntryId}', LeaveWaitlistPlace::class)->where($id)->name('leave');
    Route::post('/{sessionWaitlistEntryId}/purchases', TakeOfferedSeat::class)->where($id)->name('take');
});
