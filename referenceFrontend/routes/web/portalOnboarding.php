<?php

/*
 * Onboarding, on the member's side (docs/design.md MEM-22, POR-12): the first page, which finds a person by
 * a name typed or a code scanned and lists the people waiting, and a person's page, which lists the steps
 * of onboarding with what each step's record says. Each step's form is a page of its own, which the
 * person's page opens in a modal: Record paper signature, Email the link, Check ID, the private photo,
 * Edit of each field a program lists, Assign card and the confirm of Grant. Use this photo, each
 * field's Confirm and Scan badge, which reads a member's badge with the camera, are presses of the person's page. Save on the date of birth asked before an agreement saves it where no age is on record. Show code to sign and New code make a code at once, and Close forgets it. Each
 * save comes back to the person's page, and a scan that finds a person goes to theirs.
 * Every route passes the sign-in door. Orientation in the Utilities card of the home opens the first page
 * (POR-22), which leads back to Home.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Onboarding\AssignCard;
use App\Http\Controllers\Portal\Onboarding\CloseSigningCode;
use App\Http\Controllers\Portal\Onboarding\Grant;
use App\Http\Controllers\Portal\Onboarding\IdentifyByScan;
use App\Http\Controllers\Portal\Onboarding\MakeSignatureRequest;
use App\Http\Controllers\Portal\Onboarding\RecordIdentityCheck;
use App\Http\Controllers\Portal\Onboarding\RecordPaperSignature;
use App\Http\Controllers\Portal\Onboarding\SaveOnboardingDateOfBirth;
use App\Http\Controllers\Portal\Onboarding\ScanBadge;
use App\Http\Controllers\Portal\Onboarding\SetPrivatePhoto;
use App\Http\Controllers\Portal\Onboarding\SetProgramField;
use App\Http\Controllers\Portal\Onboarding\ShowAssignCard;
use App\Http\Controllers\Portal\Onboarding\ShowCheckId;
use App\Http\Controllers\Portal\Onboarding\ShowEmailLink;
use App\Http\Controllers\Portal\Onboarding\ShowGrant;
use App\Http\Controllers\Portal\Onboarding\ShowOnboarding;
use App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson;
use App\Http\Controllers\Portal\Onboarding\ShowPrivatePhoto;
use App\Http\Controllers\Portal\Onboarding\ShowProgramField;
use App\Http\Controllers\Portal\Onboarding\ShowRecordPaperSignature;
use App\Http\Controllers\Portal\Onboarding\UseGivenPhoto;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('portal/onboarding')->middleware(RequireSignIn::ALIAS)->name('portal.onboarding')->group(function (): void {
    Route::match(['GET', 'POST'], '/', ShowOnboarding::class);
    Route::post('/scan', IdentifyByScan::class)->name('.scan');
    Route::prefix('{personId}')->where(['personId' => '[A-Za-z0-9]{22}'])->group(function (): void {
        Route::get('/', ShowOnboardingPerson::class)->name('.person');
        Route::get('/paperSignatures/new', ShowRecordPaperSignature::class)->name('.paperSignatures.create');
        Route::post('/paperSignatures', RecordPaperSignature::class)->name('.paperSignatures.store');
        Route::put('/dateOfBirth', SaveOnboardingDateOfBirth::class)->name('.dateOfBirth');
        Route::post('/signatureRequests', MakeSignatureRequest::class)->name('.signatureRequests');
        Route::get('/signatureRequests/email', ShowEmailLink::class)->name('.signatureRequests.email');
        Route::delete('/signingCode', CloseSigningCode::class)->name('.signingCode.close');
        Route::get('/identityChecks/new', ShowCheckId::class)->name('.identityChecks.create');
        Route::post('/identityChecks', RecordIdentityCheck::class)->name('.identityChecks.store');
        Route::get('/privatePhoto/edit', ShowPrivatePhoto::class)->name('.privatePhoto.edit');
        Route::put('/privatePhoto', SetPrivatePhoto::class)->name('.privatePhoto.set');
        Route::get('/accessCards/new', ShowAssignCard::class)->name('.accessCards.create');
        Route::post('/accessCards', AssignCard::class)->name('.accessCards.store');
        Route::post('/badgeScans', ScanBadge::class)->name('.badgeScans');
        Route::get('/programFields/{field}/edit', ShowProgramField::class)->where(['field' => '[A-Za-z0-9:]{1,60}'])->name('.programFields.edit');
        Route::patch('/programFields', SetProgramField::class)->name('.programFields.set');
        Route::post('/privatePhoto/fromPhoto', UseGivenPhoto::class)->name('.privatePhoto.fromPhoto');
        Route::get('/grant', ShowGrant::class)->name('.grant');
        Route::post('/grant', Grant::class)->name('.grant.store');
    });
});
