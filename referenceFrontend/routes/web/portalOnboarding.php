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
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

Route::prefix('portal/onboarding')->middleware(RequireSignIn::ALIAS)->name('portal.onboarding')->group(function (): void {
    Route::match(['GET', 'POST'], '/', ShowOnboarding::class);
    Route::post('/scan', IdentifyByScan::class)->name('.scan');
    Route::prefix('{personId}')->where(['personId' => Ids::PATTERN])->group(function (): void {
        Route::get('/', ShowOnboardingPerson::class)->name('.person');
        Route::get('/paper-signatures/new', ShowRecordPaperSignature::class)->name('.paperSignatures.create');
        Route::post('/paper-signatures', RecordPaperSignature::class)->name('.paperSignatures.store');
        Route::put('/date-of-birth', SaveOnboardingDateOfBirth::class)->name('.dateOfBirth');
        Route::post('/signature-requests', MakeSignatureRequest::class)->name('.signatureRequests');
        Route::get('/signature-requests/email', ShowEmailLink::class)->name('.signatureRequests.email');
        Route::delete('/signing-code', CloseSigningCode::class)->name('.signingCode.close');
        Route::get('/identity-checks/new', ShowCheckId::class)->name('.identityChecks.create');
        Route::post('/identity-checks', RecordIdentityCheck::class)->name('.identityChecks.store');
        Route::get('/private-photo/edit', ShowPrivatePhoto::class)->name('.privatePhoto.edit');
        Route::put('/private-photo', SetPrivatePhoto::class)->name('.privatePhoto.set');
        Route::get('/access-cards/new', ShowAssignCard::class)->name('.accessCards.create');
        Route::post('/access-cards', AssignCard::class)->name('.accessCards.store');
        Route::post('/badge-scans', ScanBadge::class)->name('.badgeScans');
        Route::get('/program-fields/{field}/edit', ShowProgramField::class)->where(['field' => '[A-Za-z0-9:]{1,60}'])->name('.programFields.edit');
        Route::patch('/program-fields', SetProgramField::class)->name('.programFields.set');
        Route::post('/private-photo/from-photo', UseGivenPhoto::class)->name('.privatePhoto.fromPhoto');
        Route::get('/grant', ShowGrant::class)->name('.grant');
        Route::post('/grant', Grant::class)->name('.grant.store');
    });
});
