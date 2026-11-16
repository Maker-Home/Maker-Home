<?php

/*
 * The member directory (docs/design.md POR-14, DIR-1 to DIR-3): searching it, one person's entry with
 * their photo where they show it, and the person's own listing, chosen on a form of its own. Every route
 * passes the sign-in door. App\Providers\PortalDirectoryServiceProvider adds the page to the member's
 * menu for a person who may search it. The member's search box leads to `portal.directory` with the
 * words typed.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Directory\ChangeListing;
use App\Http\Controllers\Portal\Directory\ShowDirectory;
use App\Http\Controllers\Portal\Directory\ShowDirectoryEntry;
use App\Http\Controllers\Portal\Directory\ShowListingForm;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = ['personId' => '[A-Za-z0-9]{22}'];

Route::prefix('portal/directory')->middleware(RequireSignIn::ALIAS)->name('portal.directory')->group(function () use ($id): void {
    Route::get('/', ShowDirectory::class);
    Route::get('/listing/edit', ShowListingForm::class)->name('.listing.edit');
    Route::put('/listing', ChangeListing::class)->name('.listing.change');
    Route::get('/{personId}', ShowDirectoryEntry::class)->where($id)->name('.entry');
});
