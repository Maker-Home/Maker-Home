<?php

/*
 * The family account (docs/design.md MEM-2, PRM-15, D142, D187): the page of the account, and the page of
 * one person on it as an adult on the account sees them. Every route passes the sign-in door.
 * App\Providers\PortalHouseholdServiceProvider adds the page to the member's menu.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Household\ShowHousehold;
use App\Http\Controllers\Portal\Household\ShowHouseholdPerson;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('portal/household')->middleware(RequireSignIn::ALIAS)->name('portal.household')->group(function (): void {
    Route::get('/', ShowHousehold::class);
    Route::get('/people/{personId}', ShowHouseholdPerson::class)->where('personId', '[A-Za-z0-9]{22}')->name('.person');
});
