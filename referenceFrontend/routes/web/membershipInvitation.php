<?php

/*
 * The pages an invitation to take a place on a plan opens (docs/design.md MEM-2, D271, SEC-32): the landing at
 * /membership-invitation, whose query carries the link's secret once, as the server writes the link, which is
 * exchanged and sent on; the invitation's page, with Accept and Decline; and the press that answers it. An
 * invitation that no longer works is said so at its own address. No route asks a sign-in: the link's token is
 * the credential, and a call from these pages carries it and never a signed-in person's token.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\MembershipInvitation\AnswerMembershipInvitation;
use App\Http\Controllers\Public\MembershipInvitation\OpenMembershipInvitationLink;
use App\Http\Controllers\Public\MembershipInvitation\ShowMembershipInvitation;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = ['membershipInvitationId' => Ids::PATTERN];

Route::prefix('membership-invitation')->name('membershipInvitation.')->group(function () use ($id): void {
    Route::get('/', OpenMembershipInvitationLink::class)->name('land');
    Route::get('/{membershipInvitationId}', ShowMembershipInvitation::class)->where($id)->name('show');
    Route::post('/{membershipInvitationId}/response', AnswerMembershipInvitation::class)->where($id)->name('response');
});
