<?php

/*
 * The admin screens for affiliations for a lower price (docs/design.md MEM-23): the affiliation types listed, one
 * made, renamed and retired; and from the Affiliations card of a person's page, the form that records an affiliation and
 * the one that ends an affiliation early. Each form is a page of its own that its list or card opens in a modal.
 * Every route passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Affiliations\CreateAffiliationType;
use App\Http\Controllers\Admin\Affiliations\EndAffiliation;
use App\Http\Controllers\Admin\Affiliations\ListAffiliationTypes;
use App\Http\Controllers\Admin\Affiliations\RecordAffiliation;
use App\Http\Controllers\Admin\Affiliations\RenameAffiliationType;
use App\Http\Controllers\Admin\Affiliations\RetireAffiliationType;
use App\Http\Controllers\Admin\Affiliations\ShowCreateAffiliationType;
use App\Http\Controllers\Admin\Affiliations\ShowEndAffiliation;
use App\Http\Controllers\Admin\Affiliations\ShowRecordAffiliation;
use App\Http\Controllers\Admin\Affiliations\ShowRenameAffiliationType;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function (): void {
    Route::get('/affiliation-types', ListAffiliationTypes::class)->name('affiliationTypes.index');
    Route::get('/affiliation-types/new', ShowCreateAffiliationType::class)->name('affiliationTypes.create');
    Route::post('/affiliation-types', CreateAffiliationType::class)->name('affiliationTypes.store');
    Route::get('/affiliation-types/{affiliationTypeId}/rename', ShowRenameAffiliationType::class)->name('affiliationTypes.rename');
    Route::patch('/affiliation-types/{affiliationTypeId}', RenameAffiliationType::class)->name('affiliationTypes.change');
    Route::delete('/affiliation-types/{affiliationTypeId}', RetireAffiliationType::class)->name('affiliationTypes.retire');
});

Route::prefix('admin/people/{personId}')->middleware(RequireSignIn::ALIAS)->where(['personId' => Ids::PATTERN])->name('admin.people.')->group(function (): void {
    Route::get('/affiliations/new', ShowRecordAffiliation::class)->name('affiliations.create');
    Route::post('/affiliations', RecordAffiliation::class)->name('affiliations.store');
    Route::get('/affiliations/{affiliationId}/end', ShowEndAffiliation::class)->where(['affiliationId' => Ids::PATTERN])->name('affiliations.end');
    Route::post('/affiliations/{affiliationId}/end', EndAffiliation::class)->where(['affiliationId' => Ids::PATTERN])->name('affiliations.ended');
});
