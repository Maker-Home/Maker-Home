<?php

/*
 * The member's membership (docs/design.md MEM-7, MEM-9, POR-6), whose card is on the member's Billing page
 * (routes/web/portalPayments.php): the page that says what canceling means before it is done, and the two
 * presses, cancel and keep; Change plan, the review of a change, its Confirm, the page that waits for its
 * payment, and Cancel change for a change that waits; and the people on the plan: Add a person, Send again and
 * Remove (MEM-2), whose presses the admin's membership page shares. Every route passes the sign-in door. None has an entry in the member's menu.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Membership\AddMembershipPerson;
use App\Http\Controllers\Portal\Membership\CancelMembership;
use App\Http\Controllers\Portal\Membership\CancelMembershipInvitation;
use App\Http\Controllers\Portal\Membership\CancelPlanChange;
use App\Http\Controllers\Portal\Membership\ChangeMembershipPlan;
use App\Http\Controllers\Portal\Membership\ReactivateMembership;
use App\Http\Controllers\Portal\Membership\RemoveMembershipPerson;
use App\Http\Controllers\Portal\Membership\SendMembershipPersonSetUpLink;
use App\Http\Controllers\Portal\Membership\ShowAddMembershipPerson;
use App\Http\Controllers\Portal\Membership\ShowCancelMembership;
use App\Http\Controllers\Portal\Membership\ShowChangePlan;
use App\Http\Controllers\Portal\Membership\ShowPlanChangeCharge;
use App\Http\Controllers\Portal\Membership\ShowReviewPlanChange;
use App\Http\Controllers\Portal\Membership\ShowSendSetUpLink;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = ['membershipId' => '[A-Za-z0-9]{22}'];
$person = [...$id, 'personId' => '[A-Za-z0-9]{22}'];
$invitation = [...$id, 'membershipInvitationId' => '[A-Za-z0-9]{22}'];

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.')->group(function () use ($id, $person, $invitation): void {
    Route::get('/membership/cancel', ShowCancelMembership::class)->name('membership.cancelPage');
    Route::put('/memberships/{membershipId}/cancellation', CancelMembership::class)->where($id)->name('membership.cancel');
    Route::delete('/memberships/{membershipId}/cancellation', ReactivateMembership::class)->where($id)->name('membership.keep');
    Route::get('/membership/plan', ShowChangePlan::class)->name('membership.changePlan');
    Route::get('/membership/plan/{planId}', ShowReviewPlanChange::class)->where('planId', '[A-Za-z0-9]{22,64}')->name('membership.review');
    Route::post('/memberships/{membershipId}/planChanges', ChangeMembershipPlan::class)->where($id)->name('membership.confirmPlan');
    Route::post('/memberships/{membershipId}/planChanges/{planChangeId}/remove', CancelPlanChange::class)->where([...$id, 'planChangeId' => '[A-Za-z0-9]{22}'])->name('membership.cancelPlanChange');
    Route::get('/membership/charges/{chargeId}', ShowPlanChangeCharge::class)->where('chargeId', '[A-Za-z0-9]{22}')->name('membership.planCharge');
    Route::get('/memberships/{membershipId}/people/new', ShowAddMembershipPerson::class)->where($id)->name('membership.people.new');
    Route::post('/memberships/{membershipId}/people', AddMembershipPerson::class)->where($id)->name('membership.people.add');
    Route::get('/memberships/{membershipId}/people/{personId}/setUpLink', ShowSendSetUpLink::class)->where($person)->name('membership.people.sendAgainForm');
    Route::post('/memberships/{membershipId}/people/{personId}/setUpLinks', SendMembershipPersonSetUpLink::class)->where($person)->name('membership.people.sendAgain');
    Route::post('/memberships/{membershipId}/people/{personId}/remove', RemoveMembershipPerson::class)->where($person)->name('membership.people.remove');
    Route::post('/memberships/{membershipId}/invitations/{membershipInvitationId}/remove', CancelMembershipInvitation::class)->where($invitation)->name('membership.invitations.cancel');
});
