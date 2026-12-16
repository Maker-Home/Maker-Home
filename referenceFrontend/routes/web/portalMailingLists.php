<?php

/*
 * A member's mailing lists (docs/design.md MSG-3, MSG-5, POR-9): the lists they may join or leave, with
 * which they are on, and the press that joins one or leaves it. Every route passes the sign-in door.
 * App\Providers\PortalMailingListsServiceProvider adds the page to the account menu. The pages an email's
 * link opens, for a person who is not signed in, are routes/web/lists.php.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\MailingLists\ChangeMailingList;
use App\Http\Controllers\Portal\MailingLists\ShowMailingLists;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = ['mailingListId' => Ids::PATTERN];

Route::prefix('portal/lists')->middleware(RequireSignIn::ALIAS)->name('portal.lists')->group(function () use ($id): void {
    Route::get('/', ShowMailingLists::class);
    Route::put('/{mailingListId}', ChangeMailingList::class)->where($id)->name('.change');
});
