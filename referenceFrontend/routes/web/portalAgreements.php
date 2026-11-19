<?php

/*
 * The page that signs an agreement, the liability waiver among them, behind the sign-in door
 * (App\Http\Controllers\Portal\Agreements\ShowSignAgreement), and its form
 * (App\Http\Controllers\Portal\Agreements\SignAgreement): the whole text, and the name typed to sign it.
 * An event's panel and the profile open it, and it comes back to the one it was opened from. Beside
 * them, the page that reads an agreement the person signed, opened from the profile
 * (App\Http\Controllers\Portal\Agreements\ShowSignedAgreement): the text of the version signed. And the
 * page on which a parent or guardian signs their part of a child's agreement
 * (App\Http\Controllers\Portal\Agreements\ShowChildAgreement), with its form
 * (App\Http\Controllers\Portal\Agreements\SignChildAgreement), opened from the child's page and from the
 * notice that asks them to sign a new version.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Agreements\ShowChildAgreement;
use App\Http\Controllers\Portal\Agreements\ShowSignAgreement;
use App\Http\Controllers\Portal\Agreements\ShowSignedAgreement;
use App\Http\Controllers\Portal\Agreements\SignAgreement;
use App\Http\Controllers\Portal\Agreements\SignChildAgreement;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$where = ['agreementKey' => '[a-z][A-Za-z0-9]{0,39}', 'versionNumber' => '[1-9][0-9]{0,8}', 'signatureId' => '[A-Za-z0-9]{22}', 'personId' => '[A-Za-z0-9]{22,64}'];

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.')->group(function () use ($where): void {
    Route::get('/agreements/{agreementKey}/versions/{versionNumber}', ShowSignAgreement::class)->where($where)->name('agreements.sign');
    Route::post('/agreements/{agreementKey}/versions/{versionNumber}/signature', SignAgreement::class)->where($where)->name('agreements.signature');
    Route::get('/profile/agreements/{signatureId}', ShowSignedAgreement::class)->where($where)->name('profile.agreement');
    Route::get('/profile/children/{personId}/agreements/{agreementKey}/versions/{versionNumber}', ShowChildAgreement::class)->where($where)->name('profile.child.agreement');
    Route::post('/profile/children/{personId}/agreements/{agreementKey}/versions/{versionNumber}/signature', SignChildAgreement::class)->where($where)->name('profile.child.agreementSignature');
});
