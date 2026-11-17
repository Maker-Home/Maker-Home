<?php

/*
 * The pages an invitation to take a place on a plan opens (docs/design.md MEM-2, D271, SEC-32): the landing at
 * /membershipInvitation, whose query carries the link's secret once, as the server writes the link, which is
 * exchanged and sent on; the invitation's page, with Accept and Decline; the press that answers it; and the page
 * that says the invitation no longer works. No route asks a sign-in: the link's token is the credential, and a
 * call from these pages carries it and never a signed-in person's token.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\MembershipInvitation\AnswerMembershipInvitation;
use App\Http\Controllers\Public\MembershipInvitation\OpenMembershipInvitationLink;
use App\Http\Controllers\Public\MembershipInvitation\ShowMembershipInvitation;
use App\Http\Controllers\Public\MembershipInvitation\ShowMembershipInvitationNotWorking;
use Illuminate\Support\Facades\Route;

$id = ['membershipInvitationId' => '[A-Za-z0-9]{22}'];

Route::prefix('membershipInvitation')->name('membershipInvitation.')->group(function () use ($id): void {
    Route::get('/', OpenMembershipInvitationLink::class)->name('land');
    Route::get('/notWorking', ShowMembershipInvitationNotWorking::class)->name('notWorking');
    Route::get('/{membershipInvitationId}', ShowMembershipInvitation::class)->where($id)->name('show');
    Route::post('/{membershipInvitationId}/response', AnswerMembershipInvitation::class)->where($id)->name('response');
});
