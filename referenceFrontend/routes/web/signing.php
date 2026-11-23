<?php

/*
 * The pages that sign a document on the person's own phone while they wait at the door (docs/design.md
 * AGR-6, SEC-32): the landing of the instructor's code at /sign, whose query carries the request's id and
 * the code's secret once, as the card draws it, which keeps the code; the landing of the emailed link at
 * /sign/open, whose query carries the link's secret once, which is exchanged; the request's page, which
 * shows the document and signs it; and the page that says a code or a link no longer works, which calls
 * nothing. No route asks a sign-in: the code's secret or the link's token is the credential, and a call
 * from these pages carries it and never a signed-in person's token.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Signing\OpenSigningCode;
use App\Http\Controllers\Public\Signing\OpenSigningLink;
use App\Http\Controllers\Public\Signing\ShowSignatureRequest;
use App\Http\Controllers\Public\Signing\ShowSigningNotWorking;
use App\Http\Controllers\Public\Signing\SignSignatureRequest;
use Illuminate\Support\Facades\Route;

$id = ['signatureRequestId' => '[A-Za-z0-9]{22,64}'];

Route::prefix('sign')->name('signing.')->group(function () use ($id): void {
    Route::get('/', OpenSigningCode::class)->name('land');
    Route::get('/open', OpenSigningLink::class)->name('open');
    Route::get('/notWorking', ShowSigningNotWorking::class)->name('notWorking');
    Route::get('/{signatureRequestId}', ShowSignatureRequest::class)->where($id)->name('show');
    Route::post('/{signatureRequestId}/signature', SignSignatureRequest::class)->where($id)->name('sign');
});
