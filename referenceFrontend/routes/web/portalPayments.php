<?php

/*
 * The member's own Billing page (docs/design.md POR-6, PAY-36, PAY-16, D222): what they owe and the next
 * charge, their invoices and payments, one invoice's own page (PAY-13), paying an invoice with the saved card or with a new one, the page
 * that says what came of a charge, saving, replacing and removing the saved card, and asking for a reimbursement
 * and withdrawing one that waits (PAY-74, PAY-78). Every route passes
 * the sign-in door. Paying with a new card and saving a card go on to the checkout page under /checkout
 * (routes/web/checkout.php), which comes back here.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Payments\PayWithNewCard;
use App\Http\Controllers\Portal\Payments\PayWithSavedMethod;
use App\Http\Controllers\Portal\Payments\RemoveMethod;
use App\Http\Controllers\Portal\Payments\SaveMethod;
use App\Http\Controllers\Portal\Payments\ShowCharge;
use App\Http\Controllers\Portal\Payments\ShowInvoice;
use App\Http\Controllers\Portal\Payments\ShowPayments;
use App\Http\Controllers\Portal\Reimbursements\AskReimbursement;
use App\Http\Controllers\Portal\Reimbursements\ShowAskReimbursement;
use App\Http\Controllers\Portal\Reimbursements\WithdrawReimbursement;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('portal/payments')->middleware(RequireSignIn::ALIAS)->name('portal.payments')->group(function () use ($id): void {
    Route::get('/', ShowPayments::class);
    Route::get('/invoices/{invoiceId}', ShowInvoice::class)->where('invoiceId', $id)->name('.invoice');
    Route::post('/invoices/{invoiceId}/saved-method-charges', PayWithSavedMethod::class)->where('invoiceId', $id)->name('.payWithSavedMethod');
    Route::post('/invoices/{invoiceId}/checkouts', PayWithNewCard::class)->where('invoiceId', $id)->name('.payWithNewCard');
    Route::get('/charges/{chargeId}', ShowCharge::class)->where('chargeId', $id)->name('.charge');
    Route::post('/method-saves', SaveMethod::class)->name('.saveMethod');
    Route::post('/method-replacements', SaveMethod::class)->defaults(SaveMethod::REPLACES, true)->name('.replaceMethod');
    Route::delete('/methods/{paymentMethodId}', RemoveMethod::class)->where('paymentMethodId', $id)->name('.removeMethod');
    Route::get('/reimbursements/new', ShowAskReimbursement::class)->name('.reimbursements.new');
    Route::post('/reimbursements', AskReimbursement::class)->name('.reimbursements.send');
    Route::delete('/reimbursements/{reimbursementRequestId}', WithdrawReimbursement::class)->where('reimbursementRequestId', $id)->name('.reimbursements.withdraw');
});
