<?php

/*
 * The admin pages of mailing lists (docs/design.md MSG-3, MSG-4, MIG-25): the list; New mailing list, a page
 * that is its form; one list's page, which is its form, with its recipients, saved to its own address; and
 * taking a list over from the import and retiring it. App\Providers\AdminMailingListsServiceProvider adds the
 * menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\MailingLists\ChangeMailingList;
use App\Http\Controllers\Admin\MailingLists\ChangeMailingListCharge;
use App\Http\Controllers\Admin\MailingLists\ListMailingLists;
use App\Http\Controllers\Admin\MailingLists\SaveMailingList;
use App\Http\Controllers\Admin\MailingLists\ShowMailingList;
use App\Http\Controllers\Admin\MailingLists\ShowMailingListForm;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/mailing-lists')->middleware(RequireSignIn::ALIAS)->name('admin.mailingLists.')->group(function () use ($id): void {
    Route::get('/', ListMailingLists::class)->name('index');
    Route::get('/new', ShowMailingListForm::class)->name('new');
    Route::post('/', SaveMailingList::class)->name('add');
    Route::get('/{mailingListId}', ShowMailingList::class)->where('mailingListId', $id)->name('show');
    Route::patch('/{mailingListId}', ChangeMailingList::class)->where('mailingListId', $id)->name('change');
    Route::post('/{mailingListId}/take-over', [ChangeMailingListCharge::class, 'takeOver'])->where('mailingListId', $id)->name('takeOver');
    Route::post('/{mailingListId}/retire', [ChangeMailingListCharge::class, 'retire'])->where('mailingListId', $id)->name('retire');
});
