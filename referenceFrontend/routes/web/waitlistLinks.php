<?php

/*
 * The pages the link in a waiting list's message opens, for a place joined without signing in (docs/design.md
 * EVT-31, SEC-32): the landing at /waitlist/open, whose query carries the link's secret once, as the server
 * writes the link, which is exchanged and sent on; the place's page, which says where it stands; Take the
 * seat, which opens the purchase of the seat offered; and leaving the list, which with an offer declines it. A
 * link that does not work is said so at its own address. No route asks a sign-in: the link's token is the
 * credential, and a call from these pages carries it and never a signed-in person's token.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Waitlist\LeaveWaitlistPlace;
use App\Http\Controllers\Public\Waitlist\OpenWaitlistLink;
use App\Http\Controllers\Public\Waitlist\ShowWaitlistPlace;
use App\Http\Controllers\Public\Waitlist\TakeOfferedSeat;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = ['sessionWaitlistEntryId' => Ids::PATTERN];

Route::prefix('waitlist')->name('waitlistLinks.')->group(function () use ($id): void {
    Route::get('/open', OpenWaitlistLink::class)->name('open');
    Route::get('/{sessionWaitlistEntryId}', ShowWaitlistPlace::class)->where($id)->name('show');
    Route::delete('/{sessionWaitlistEntryId}', LeaveWaitlistPlace::class)->where($id)->name('leave');
    Route::post('/{sessionWaitlistEntryId}/purchases', TakeOfferedSeat::class)->where($id)->name('take');
});
