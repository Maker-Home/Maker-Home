<?php

/*
 * The member's Manage membership (docs/design.md MEM-7, MEM-9, POR-6): the page, the page that says what canceling
 * means before it is done, and the two presses, cancel and keep; Change plan, the review of a change, its
 * Confirm, and the page that waits for its payment; and the people on the plan: Add a person, Send again and
 * Remove (MEM-2), whose presses the admin's membership page shares. Every route passes the sign-in door.
 * App\Providers\PortalMembershipServiceProvider adds the page to the member's menu.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Membership\AddMembershipPerson;
use App\Http\Controllers\Portal\Membership\CancelMembership;
use App\Http\Controllers\Portal\Membership\CancelMembershipInvitation;
use App\Http\Controllers\Portal\Membership\ChangeMembershipPlan;
use App\Http\Controllers\Portal\Membership\ReactivateMembership;
use App\Http\Controllers\Portal\Membership\RemoveMembershipPerson;
use App\Http\Controllers\Portal\Membership\SendMembershipPersonSetUpLink;
use App\Http\Controllers\Portal\Membership\ShowCancelMembership;
use App\Http\Controllers\Portal\Membership\ShowChangePlan;
use App\Http\Controllers\Portal\Membership\ShowMembership;
use App\Http\Controllers\Portal\Membership\ShowPlanChangeCharge;
use App\Http\Controllers\Portal\Membership\ShowReviewPlanChange;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = ['membershipId' => '[A-Za-z0-9]{22}'];
$person = [...$id, 'personId' => '[A-Za-z0-9]{22}'];
$invitation = [...$id, 'membershipInvitationId' => '[A-Za-z0-9]{22}'];

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.')->group(function () use ($id, $person, $invitation): void {
    Route::get('/membership', ShowMembership::class)->name('membership');
    Route::get('/membership/cancel', ShowCancelMembership::class)->name('membership.cancelPage');
    Route::put('/memberships/{membershipId}/cancellation', CancelMembership::class)->where($id)->name('membership.cancel');
    Route::delete('/memberships/{membershipId}/cancellation', ReactivateMembership::class)->where($id)->name('membership.keep');
    Route::get('/membership/plan', ShowChangePlan::class)->name('membership.changePlan');
    Route::get('/membership/plan/{planId}', ShowReviewPlanChange::class)->where('planId', '[A-Za-z0-9]{22,64}')->name('membership.review');
    Route::post('/memberships/{membershipId}/planChanges', ChangeMembershipPlan::class)->where($id)->name('membership.confirmPlan');
    Route::get('/membership/charges/{chargeId}', ShowPlanChangeCharge::class)->where('chargeId', '[A-Za-z0-9]{22}')->name('membership.planCharge');
    Route::post('/memberships/{membershipId}/people', AddMembershipPerson::class)->where($id)->name('membership.people.add');
    Route::post('/memberships/{membershipId}/people/{personId}/setUpLinks', SendMembershipPersonSetUpLink::class)->where($person)->name('membership.people.sendAgain');
    Route::post('/memberships/{membershipId}/people/{personId}/remove', RemoveMembershipPerson::class)->where($person)->name('membership.people.remove');
    Route::post('/memberships/{membershipId}/invitations/{membershipInvitationId}/remove', CancelMembershipInvitation::class)->where($invitation)->name('membership.invitations.cancel');
});
