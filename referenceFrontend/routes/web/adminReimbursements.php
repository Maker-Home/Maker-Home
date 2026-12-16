<?php

/*
 * The treasurer's page Reimbursements (docs/design.md PAY-76 to PAY-78): its Waiting tab, its To pay tab, whose
 * Record payment opens the payment of instructor pay's page, and its All tab; and a request's Approve, Decline and
 * Void, each a form of its own opened in a modal, with its save, from this page or, for a request that names a
 * class, from the page Instructor pay. App\Providers\AdminReimbursementsServiceProvider adds the page to the menu.
 * Each is behind the sign-in door, and the API says who may.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Reimbursements\ApproveReimbursement;
use App\Http\Controllers\Admin\Reimbursements\DeclineReimbursement;
use App\Http\Controllers\Admin\Reimbursements\ReimbursementLists;
use App\Http\Controllers\Admin\Reimbursements\ShowReimbursementAnswer;
use App\Http\Controllers\Admin\Reimbursements\ShowReimbursementList;
use App\Http\Controllers\Admin\Reimbursements\ShowReimbursementsToPay;
use App\Http\Controllers\Admin\Reimbursements\VoidReimbursement;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function () use ($id): void {
    Route::get('/reimbursements', ShowReimbursementList::class)->defaults('tab', ReimbursementLists::WAITING)->name('reimbursements.index');
    Route::get('/reimbursements/to-pay', ShowReimbursementsToPay::class)->name('reimbursements.toPay');
    Route::get('/reimbursements/all', ShowReimbursementList::class)->defaults('tab', ReimbursementLists::ALL)->name('reimbursements.all');
    foreach (['approve' => ApproveReimbursement::class, 'decline' => DeclineReimbursement::class, 'void' => VoidReimbursement::class] as $answer => $send) {
        Route::get('/reimbursements/{reimbursementRequestId}/'.$answer, ShowReimbursementAnswer::class)->where('reimbursementRequestId', $id)->defaults('answer', $answer)->name('reimbursements.'.$answer.'Form');
        Route::post('/reimbursements/{reimbursementRequestId}/'.$answer, $send)->where('reimbursementRequestId', $id)->name('reimbursements.'.$answer);
    }
});
