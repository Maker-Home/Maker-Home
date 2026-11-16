<?php

/*
 * The member's Manage membership (docs/design.md MEM-9, POR-6): the page, the page that says what canceling
 * means before it is done, and the two presses, cancel and keep. Every route passes the sign-in door.
 * App\Providers\PortalMembershipServiceProvider adds the page to the member's menu.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Membership\CancelMembership;
use App\Http\Controllers\Portal\Membership\ReactivateMembership;
use App\Http\Controllers\Portal\Membership\ShowCancelMembership;
use App\Http\Controllers\Portal\Membership\ShowMembership;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = ['membershipId' => '[A-Za-z0-9]{22}'];

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.')->group(function () use ($id): void {
    Route::get('/membership', ShowMembership::class)->name('membership');
    Route::get('/membership/cancel', ShowCancelMembership::class)->name('membership.cancelPage');
    Route::put('/memberships/{membershipId}/cancellation', CancelMembership::class)->where($id)->name('membership.cancel');
    Route::delete('/memberships/{membershipId}/cancellation', ReactivateMembership::class)->where($id)->name('membership.keep');
});
