<?php

/*
 * The admin pages of mailing lists (docs/design.md MSG-3, MSG-4, MIG-25): the list, the form that makes
 * one and the form that changes one, one list with its recipients, and taking a list over from the
 * import and retiring it. App\Providers\AdminMailingListsServiceProvider adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\MailingLists\ChangeMailingListCharge;
use App\Http\Controllers\Admin\MailingLists\ListMailingLists;
use App\Http\Controllers\Admin\MailingLists\SaveMailingList;
use App\Http\Controllers\Admin\MailingLists\ShowMailingList;
use App\Http\Controllers\Admin\MailingLists\ShowMailingListForm;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/mailingLists')->middleware(RequireSignIn::ALIAS)->name('admin.mailingLists.')->group(function () use ($id): void {
    Route::get('/', ListMailingLists::class)->name('index');
    Route::get('/new', ShowMailingListForm::class)->name('new');
    Route::post('/', SaveMailingList::class)->name('add');
    Route::get('/{mailingListId}', ShowMailingList::class)->where('mailingListId', $id)->name('show');
    Route::get('/{mailingListId}/edit', ShowMailingListForm::class)->where('mailingListId', $id)->name('edit');
    Route::patch('/{mailingListId}', SaveMailingList::class)->where('mailingListId', $id)->name('change');
    Route::post('/{mailingListId}/takeOver', [ChangeMailingListCharge::class, 'takeOver'])->where('mailingListId', $id)->name('takeOver');
    Route::post('/{mailingListId}/retire', [ChangeMailingListCharge::class, 'retire'])->where('mailingListId', $id)->name('retire');
});
