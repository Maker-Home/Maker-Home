<?php

/*
 * Joining online (docs/design.md MEM-4, D224, D243), under /join and open to anyone: the plans, the plan
 * chosen with the form that starts joining, and the pages of one joining this browser started, each
 * agreement on a page of its own, the press that goes on to the checkout page and the one that finishes
 * where nothing is to pay, the press that lets a joining go to choose another plan, the one that lets it
 * go to correct the email address typed, "Apply" and "Remove" of a discount code under what it pays, a donation added to it or taken off, and "Done", which forgets a joining once it is paid. A person signed in uses the same pages and joins as themselves. No route asks a
 * sign-in: a joining is reached only through this browser's session, which keeps its secret.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Join\ApplyJoiningCode;
use App\Http\Controllers\Public\Join\CancelJoining;
use App\Http\Controllers\Public\Join\ChangeJoiningAddress;
use App\Http\Controllers\Public\Join\ClearJoiningDonation;
use App\Http\Controllers\Public\Join\CompleteJoining;
use App\Http\Controllers\Public\Join\FinishWithJoining;
use App\Http\Controllers\Public\Join\MovedJoiningAgreement;
use App\Http\Controllers\Public\Join\PayForJoining;
use App\Http\Controllers\Public\Join\RemoveJoiningCode;
use App\Http\Controllers\Public\Join\SetJoiningDonation;
use App\Http\Controllers\Public\Join\ShowJoining;
use App\Http\Controllers\Public\Join\ShowJoiningAgreement;
use App\Http\Controllers\Public\Join\ShowPlan;
use App\Http\Controllers\Public\Join\ShowPlans;
use App\Http\Controllers\Public\Join\SignJoiningAgreement;
use App\Http\Controllers\Public\Join\StartJoining;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$plan = ['planId' => Ids::PATTERN];
$purchase = ['purchaseId' => Ids::PATTERN];
$agreement = [...$purchase, 'documentId' => Ids::PATTERN, 'versionNumber' => '[1-9][0-9]{0,8}'];

Route::prefix('join')->name('join')->group(function () use ($plan, $purchase, $agreement): void {
    Route::get('/', ShowPlans::class);
    Route::get('/plans/{planId}', ShowPlan::class)->where($plan)->name('.plan');
    Route::post('/plans/{planId}/purchases', StartJoining::class)->where($plan)->name('.start');
    Route::get('/purchases/{purchaseId}', ShowJoining::class)->where($purchase)->name('.purchase');
    Route::get('/purchases/{purchaseId}/agreements/{documentId}/versions/{versionNumber}', ShowJoiningAgreement::class)->where($agreement)->name('.agreement');
    Route::post('/purchases/{purchaseId}/agreements/{documentId}/versions/{versionNumber}/signature', SignJoiningAgreement::class)->where($agreement)->name('.signature');
    Route::match(['GET', 'POST'], '/purchases/{purchaseId}/agreements/{oldKey}/versions/{versionNumber}/{signature?}', MovedJoiningAgreement::class)
        ->where([...$purchase, 'oldKey' => MovedJoiningAgreement::OLD_KEY, 'versionNumber' => '[1-9][0-9]{0,8}', 'signature' => 'signature'])->name('.agreementMoved');
    Route::post('/purchases/{purchaseId}/checkouts', PayForJoining::class)->where($purchase)->name('.checkouts');
    Route::post('/purchases/{purchaseId}/completion', CompleteJoining::class)->where($purchase)->name('.completion');
    Route::post('/purchases/{purchaseId}/cancellation', CancelJoining::class)->where($purchase)->name('.cancellation');
    Route::post('/purchases/{purchaseId}/address', ChangeJoiningAddress::class)->where($purchase)->name('.address');
    Route::post('/purchases/{purchaseId}/done', FinishWithJoining::class)->where($purchase)->name('.done');
    Route::put('/purchases/{purchaseId}/discount-code', ApplyJoiningCode::class)->where($purchase)->name('.discountCode');
    Route::delete('/purchases/{purchaseId}/discount-code', RemoveJoiningCode::class)->where($purchase)->name('.discountCodeRemove');
    Route::put('/purchases/{purchaseId}/donation', SetJoiningDonation::class)->where($purchase)->name('.donation');
    Route::delete('/purchases/{purchaseId}/donation', ClearJoiningDonation::class)->where($purchase)->name('.donationRemove');
});
