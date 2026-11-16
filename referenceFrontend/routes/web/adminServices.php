<?php

/*
 * The admin pages of extra services (docs/design.md SVC-1 to SVC-12): the list of services and the form
 * that adds or changes one; a service's units, the form that adds or changes one, a unit with who holds
 * it, retiring it and confirming it was emptied; who holds what, one holding, and ending it; and giving
 * a person a service, from the person's page. Every route passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Services\AssignService;
use App\Http\Controllers\Admin\Services\ConfirmUnitEmpty;
use App\Http\Controllers\Admin\Services\EndHolding;
use App\Http\Controllers\Admin\Services\ListHoldings;
use App\Http\Controllers\Admin\Services\ListServices;
use App\Http\Controllers\Admin\Services\ListServiceUnits;
use App\Http\Controllers\Admin\Services\RetireUnit;
use App\Http\Controllers\Admin\Services\SaveService;
use App\Http\Controllers\Admin\Services\SaveUnit;
use App\Http\Controllers\Admin\Services\ShowAssignService;
use App\Http\Controllers\Admin\Services\ShowHolding;
use App\Http\Controllers\Admin\Services\ShowServiceForm;
use App\Http\Controllers\Admin\Services\ShowUnit;
use App\Http\Controllers\Admin\Services\ShowUnitForm;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22}';

Route::prefix('admin/services')->middleware(RequireSignIn::ALIAS)->name('admin.services.')->group(function () use ($id): void {
    Route::get('/', ListServices::class)->name('index');
    Route::get('/new', ShowServiceForm::class)->name('new');
    Route::post('/', SaveService::class)->name('add');
    Route::get('/holdings', ListHoldings::class)->name('holdings');
    Route::get('/holdings/{serviceHoldingId}', ShowHolding::class)->where('serviceHoldingId', $id)->name('holding');
    Route::put('/holdings/{serviceHoldingId}/ending', EndHolding::class)->where('serviceHoldingId', $id)->name('holding.end');
    Route::get('/units/{serviceUnitId}', ShowUnit::class)->where('serviceUnitId', $id)->name('unit');
    Route::get('/units/{serviceUnitId}/change', [ShowUnitForm::class, 'change'])->where('serviceUnitId', $id)->name('unit.edit');
    Route::patch('/units/{serviceUnitId}', [SaveUnit::class, 'change'])->where('serviceUnitId', $id)->name('unit.change');
    Route::delete('/units/{serviceUnitId}', RetireUnit::class)->where('serviceUnitId', $id)->name('unit.retire');
    Route::post('/units/{serviceUnitId}/releases', ConfirmUnitEmpty::class)->where('serviceUnitId', $id)->name('unit.empty');
    Route::get('/{serviceId}/change', ShowServiceForm::class)->where('serviceId', $id)->name('edit');
    Route::patch('/{serviceId}', SaveService::class)->where('serviceId', $id)->name('change');
    Route::get('/{serviceId}/units', ListServiceUnits::class)->where('serviceId', $id)->name('units');
    Route::get('/{serviceId}/units/new', [ShowUnitForm::class, 'add'])->where('serviceId', $id)->name('units.new');
    Route::post('/{serviceId}/units', [SaveUnit::class, 'add'])->where('serviceId', $id)->name('units.add');
});

Route::prefix('admin/people/{personId}/services')->middleware(RequireSignIn::ALIAS)->where(['personId' => $id])->name('admin.people.services.')->group(function (): void {
    Route::get('/new', ShowAssignService::class)->name('create');
    Route::post('/', AssignService::class)->name('store');
});
