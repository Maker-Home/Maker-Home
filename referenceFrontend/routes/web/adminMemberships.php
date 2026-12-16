<?php

/*
 * The admin screens' plans and memberships (docs/design.md MEM-3, MEM-6, MEM-11): plans listed, made and
 * changed, the areas and the hours each grants among its fields (ACC-16); a membership read, ended early, canceled and kept for its payer, its plan changed for its payer with its
 * review and a scheduled change removed (MEM-7), the people on its plan added, sent their link again and taken off with the
 * member's own presses (MEM-2), free months given to it and taken back (PAY-73), and its renewal resumed, and one assigned to a person, at an address under the
 * person's. Memberships have no list of their own: the list of people is filtered by standing and by plan
 * (ADM-1, D238).
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Memberships\AssignMembership;
use App\Http\Controllers\Admin\Memberships\CancelMembership;
use App\Http\Controllers\Admin\Memberships\CancelPlanChange;
use App\Http\Controllers\Admin\Memberships\ChangeMembershipPlan;
use App\Http\Controllers\Admin\Memberships\ChangePlan;
use App\Http\Controllers\Admin\Memberships\CreatePlan;
use App\Http\Controllers\Admin\Memberships\EndMembership;
use App\Http\Controllers\Admin\Memberships\GiveFreeMonths;
use App\Http\Controllers\Admin\Memberships\ListPlans;
use App\Http\Controllers\Admin\Memberships\ReactivateMembership;
use App\Http\Controllers\Admin\Memberships\ResumeRenewal;
use App\Http\Controllers\Admin\Memberships\ShowAssignMembership;
use App\Http\Controllers\Admin\Memberships\ShowChangeMembershipPlan;
use App\Http\Controllers\Admin\Memberships\ShowCreatePlan;
use App\Http\Controllers\Admin\Memberships\ShowMembership;
use App\Http\Controllers\Admin\Memberships\ShowPlan;
use App\Http\Controllers\Admin\Memberships\ShowReviewMembershipPlanChange;
use App\Http\Controllers\Admin\Memberships\TakeBackFreeMonths;
use App\Http\Controllers\Portal\Membership\AddMembershipPerson;
use App\Http\Controllers\Portal\Membership\CancelMembershipInvitation;
use App\Http\Controllers\Portal\Membership\RemoveMembershipPerson;
use App\Http\Controllers\Portal\Membership\SendMembershipPersonSetUpLink;
use App\Http\Controllers\Portal\Membership\ShowAddMembershipPerson;
use App\Http\Controllers\Portal\Membership\ShowSendSetUpLink;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function (): void {
    Route::get('/plans', ListPlans::class)->name('plans.index');
    Route::get('/plans/new', ShowCreatePlan::class)->name('plans.create');
    Route::post('/plans', CreatePlan::class)->name('plans.store');
    Route::get('/plans/{planId}', ShowPlan::class)->name('plans.show');
    Route::patch('/plans/{planId}', ChangePlan::class)->name('plans.change');
    Route::get('/memberships/{membershipId}', ShowMembership::class)->name('memberships.show');
    Route::post('/memberships/{membershipId}/end', EndMembership::class)->name('memberships.end');
    Route::post('/memberships/{membershipId}/resume-renewal', ResumeRenewal::class)->name('memberships.resumeRenewal');
    Route::post('/memberships/{membershipId}/free-months', GiveFreeMonths::class)->name('memberships.giveFreeMonths');
    Route::post('/memberships/{membershipId}/free-month-grants/{freeMonthGrantId}/take-back', TakeBackFreeMonths::class)->name('memberships.takeBackFreeMonths');
    Route::post('/memberships/{membershipId}/cancel', CancelMembership::class)->name('memberships.cancel');
    Route::post('/memberships/{membershipId}/keep', ReactivateMembership::class)->name('memberships.keep');
    Route::get('/memberships/{membershipId}/plan', ShowChangeMembershipPlan::class)->name('memberships.plan');
    Route::get('/memberships/{membershipId}/plan/{planId}', ShowReviewMembershipPlanChange::class)->name('memberships.review');
    Route::post('/memberships/{membershipId}/plan-changes', ChangeMembershipPlan::class)->name('memberships.changePlan');
    Route::post('/memberships/{membershipId}/plan-changes/{planChangeId}/remove', CancelPlanChange::class)->name('memberships.cancelPlanChange');
    Route::get('/memberships/{membershipId}/people/new', ShowAddMembershipPerson::class)->name('memberships.people.new');
    Route::post('/memberships/{membershipId}/people', AddMembershipPerson::class)->name('memberships.people.add');
    Route::get('/memberships/{membershipId}/people/{personId}/set-up-link', ShowSendSetUpLink::class)->name('memberships.people.sendAgainForm');
    Route::post('/memberships/{membershipId}/people/{personId}/set-up-links', SendMembershipPersonSetUpLink::class)->name('memberships.people.sendAgain');
    Route::post('/memberships/{membershipId}/people/{personId}/remove', RemoveMembershipPerson::class)->name('memberships.people.remove');
    Route::post('/memberships/{membershipId}/invitations/{membershipInvitationId}/remove', CancelMembershipInvitation::class)->name('memberships.invitations.cancel');
    Route::get('/people/{personId}/memberships/new', ShowAssignMembership::class)->name('people.memberships.create');
    Route::post('/people/{personId}/memberships', AssignMembership::class)->name('people.memberships.store');
});
