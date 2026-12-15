<?php

/*
 * The books (docs/design.md PAY-15, QBO-4, QBO-6, W-150): the page Accounting postings, Retry and Post again
 * on a posting, pressed there or on a record's page, and Set vendor and Set customer, the form that names a
 * person's vendor or customer in the books, from a posting that waits on the page Accounting postings.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Accounting\ListAccountingPostings;
use App\Http\Controllers\Admin\Accounting\RetryAccountingPosting;
use App\Http\Controllers\Admin\Accounting\SetAccountingPayee;
use App\Http\Controllers\Admin\Accounting\ShowSetAccountingPayee;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/accountingPostings')->middleware(RequireSignIn::ALIAS)->name('admin.accountingPostings.')->group(function () use ($id): void {
    Route::get('/', ListAccountingPostings::class)->name('index');
    Route::post('/{postingId}/{act}', RetryAccountingPosting::class)->where(['postingId' => $id, 'act' => 'retry|repost'])->name('act');
});

Route::prefix('admin/people')->middleware(RequireSignIn::ALIAS)->name('admin.people.accountingPayees.')->group(function () use ($id): void {
    Route::get('/{personId}/accountingPayees/new', ShowSetAccountingPayee::class)->where('personId', $id)->name('new');
    Route::post('/{personId}/accountingPayees', SetAccountingPayee::class)->where('personId', $id)->name('create');
});
