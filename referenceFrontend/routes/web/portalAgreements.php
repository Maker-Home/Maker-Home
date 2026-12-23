<?php

/*
 * The page that signs an agreement, behind the sign-in door, and its form: the whole text, and the name
 * typed to sign it (AGR-2, AGR-5, AGE-5). A session's panel and the profile open it, and it comes back to
 * the one it was opened from. Beside them, the page that reads an agreement the person signed, opened from
 * the profile: the text of the version signed. And the page on which a parent or guardian signs their part
 * of a child's agreement, with its form, opened from the child's page, from the notice that asks them to
 * sign a new version and from the child's registrations, and coming back to the child's registrations
 * where opened from them, and to the child's page otherwise. Each names the agreement by its document's id;
 * a link that names an agreement's key lands on the profile.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Agreements\ShowChildAgreement;
use App\Http\Controllers\Portal\Agreements\ShowSignAgreement;
use App\Http\Controllers\Portal\Agreements\ShowSignedAgreement;
use App\Http\Controllers\Portal\Agreements\SignAgreement;
use App\Http\Controllers\Portal\Agreements\SignChildAgreement;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

// A page that signs takes any id or key, so a link that names an agreement's key lands on the profile; a signature takes an id alone.
$where = ['documentId' => '[A-Za-z0-9]{1,64}', 'versionNumber' => '[1-9][0-9]{0,8}', 'signatureId' => Ids::PATTERN, 'personId' => Ids::PATTERN];
$signed = [...$where, 'documentId' => Ids::PATTERN];

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.')->group(function () use ($where, $signed): void {
    Route::get('/agreements/{documentId}/versions/{versionNumber}', ShowSignAgreement::class)->where($where)->name('agreements.sign');
    Route::post('/agreements/{documentId}/versions/{versionNumber}/signature', SignAgreement::class)->where($signed)->name('agreements.signature');
    Route::get('/profile/agreements/{signatureId}', ShowSignedAgreement::class)->where($where)->name('profile.agreement');
    Route::get('/profile/children/{personId}/agreements/{documentId}/versions/{versionNumber}', ShowChildAgreement::class)->where($where)->name('profile.child.agreement');
    Route::post('/profile/children/{personId}/agreements/{documentId}/versions/{versionNumber}/signature', SignChildAgreement::class)->where($signed)->name('profile.child.agreementSignature');
});
