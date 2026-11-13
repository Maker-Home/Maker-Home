<?php

/*
 * The admin screens' plans and memberships (docs/design.md MEM-3, MEM-6, MEM-11): plans listed, made and
 * changed; memberships listed, read and assigned.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Memberships\AssignMembership;
use App\Http\Controllers\Admin\Memberships\ChangePlan;
use App\Http\Controllers\Admin\Memberships\CreatePlan;
use App\Http\Controllers\Admin\Memberships\ListMemberships;
use App\Http\Controllers\Admin\Memberships\ListPlans;
use App\Http\Controllers\Admin\Memberships\ShowAssignMembership;
use App\Http\Controllers\Admin\Memberships\ShowCreatePlan;
use App\Http\Controllers\Admin\Memberships\ShowMembership;
use App\Http\Controllers\Admin\Memberships\ShowPlan;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function (): void {
    Route::get('/plans', ListPlans::class)->name('plans.index');
    Route::get('/plans/new', ShowCreatePlan::class)->name('plans.create');
    Route::post('/plans', CreatePlan::class)->name('plans.store');
    Route::get('/plans/{planId}', ShowPlan::class)->name('plans.show');
    Route::post('/plans/{planId}', ChangePlan::class)->name('plans.change');
    Route::get('/memberships', ListMemberships::class)->name('memberships.index');
    Route::get('/memberships/new', ShowAssignMembership::class)->name('memberships.create');
    Route::post('/memberships', AssignMembership::class)->name('memberships.store');
    Route::get('/memberships/{membershipId}', ShowMembership::class)->name('memberships.show');
});
