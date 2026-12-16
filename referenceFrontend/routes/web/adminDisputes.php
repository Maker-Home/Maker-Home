<?php

/*
 * The admin's disputes (docs/design.md PAY-11, W-16): the list, open ones first, and one dispute with its
 * reports and notes, and the form that adds a note.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Money\Disputes\AddDisputeNote;
use App\Http\Controllers\Admin\Money\Disputes\ListDisputes;
use App\Http\Controllers\Admin\Money\Disputes\ShowAddDisputeNote;
use App\Http\Controllers\Admin\Money\Disputes\ShowDispute;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/disputes')->middleware(RequireSignIn::ALIAS)->name('admin.disputes.')->group(function () use ($id): void {
    Route::get('/', ListDisputes::class)->name('index');
    Route::get('/{disputeId}', ShowDispute::class)->where('disputeId', $id)->name('show');
    Route::get('/{disputeId}/note', ShowAddDisputeNote::class)->where('disputeId', $id)->name('note');
    Route::post('/{disputeId}/notes', AddDisputeNote::class)->where('disputeId', $id)->name('notes');
});
