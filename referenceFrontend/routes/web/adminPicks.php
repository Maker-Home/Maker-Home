<?php

/*
 * The search pages a line of pills adds from (<x-pills-field>, docs/codingStandards.md, Pages): the
 * certifications, the event categories, the agreements, the areas and tools together, the fields a course's
 * instructors can be let edit, the Store's items, the mailing lists, the roles, the areas alone, the
 * system admins, the people of the roll and one course's instructors, each listing up
 * to 20 by name, which the line's combobox asks by POST with script and which is a page of its own with
 * script off;
 * and the result of one with script off, which leads back to the form with the thing added. The addresses
 * are App\Support\Kit\Pills::SEARCHES.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Picks\AddPick;
use App\Http\Controllers\Admin\Picks\SearchAgreements;
use App\Http\Controllers\Admin\Picks\SearchAreas;
use App\Http\Controllers\Admin\Picks\SearchCategories;
use App\Http\Controllers\Admin\Picks\SearchCertifications;
use App\Http\Controllers\Admin\Picks\SearchCourseFields;
use App\Http\Controllers\Admin\Picks\SearchCourseInstructors;
use App\Http\Controllers\Admin\Picks\SearchGlobalAdmins;
use App\Http\Controllers\Admin\Picks\SearchMailingLists;
use App\Http\Controllers\Admin\Picks\SearchPeople;
use App\Http\Controllers\Admin\Picks\SearchPlaces;
use App\Http\Controllers\Admin\Picks\SearchRoles;
use App\Http\Controllers\Admin\Picks\SearchStoreItems;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/picks')->middleware(RequireSignIn::ALIAS)->name('admin.picks.')->group(function (): void {
    Route::match(['GET', 'POST'], '/certifications', SearchCertifications::class)->name('certifications');
    Route::match(['GET', 'POST'], '/categories', SearchCategories::class)->name('categories');
    Route::match(['GET', 'POST'], '/agreements', SearchAgreements::class)->name('agreements');
    Route::match(['GET', 'POST'], '/places', SearchPlaces::class)->name('places');
    Route::match(['GET', 'POST'], '/courseFields', SearchCourseFields::class)->name('courseFields');
    Route::match(['GET', 'POST'], '/storeItems', SearchStoreItems::class)->name('storeItems');
    Route::match(['GET', 'POST'], '/mailingLists', SearchMailingLists::class)->name('mailingLists');
    Route::match(['GET', 'POST'], '/roles', SearchRoles::class)->name('roles');
    Route::match(['GET', 'POST'], '/areas', SearchAreas::class)->name('areas');
    Route::match(['GET', 'POST'], '/globalAdmins', SearchGlobalAdmins::class)->name('globalAdmins');
    Route::match(['GET', 'POST'], '/people', SearchPeople::class)->name('people');
    Route::match(['GET', 'POST'], '/courseInstructors', SearchCourseInstructors::class)->name('courseInstructors');
    Route::get('/add', AddPick::class)->name('add');
});
