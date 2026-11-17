<?php

/*
 * The admin pages of extra items (docs/design.md SVC-1 to SVC-12): the list of items and the form
 * that adds or changes one; an item's units, the form that adds or changes one, a unit with who holds
 * it, retiring it and confirming it was emptied; who holds what, one holding, and ending it; and giving
 * a person an item, from the person's page. Every route passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Items\AssignItem;
use App\Http\Controllers\Admin\Items\ConfirmUnitEmpty;
use App\Http\Controllers\Admin\Items\EndHolding;
use App\Http\Controllers\Admin\Items\ListHoldings;
use App\Http\Controllers\Admin\Items\ListItems;
use App\Http\Controllers\Admin\Items\ListItemUnits;
use App\Http\Controllers\Admin\Items\RetireUnit;
use App\Http\Controllers\Admin\Items\SaveItem;
use App\Http\Controllers\Admin\Items\SaveUnit;
use App\Http\Controllers\Admin\Items\ShowAssignItem;
use App\Http\Controllers\Admin\Items\ShowHolding;
use App\Http\Controllers\Admin\Items\ShowItemForm;
use App\Http\Controllers\Admin\Items\ShowUnit;
use App\Http\Controllers\Admin\Items\ShowUnitForm;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22}';

Route::prefix('admin/services')->middleware(RequireSignIn::ALIAS)->name('admin.items.')->group(function () use ($id): void {
    Route::get('/', ListItems::class)->name('index');
    Route::get('/new', ShowItemForm::class)->name('new');
    Route::post('/', SaveItem::class)->name('add');
    Route::get('/holdings', ListHoldings::class)->name('holdings');
    Route::get('/holdings/{recurringItemId}', ShowHolding::class)->where('recurringItemId', $id)->name('holding');
    Route::put('/holdings/{recurringItemId}/ending', EndHolding::class)->where('recurringItemId', $id)->name('holding.end');
    Route::get('/units/{itemUnitId}', ShowUnit::class)->where('itemUnitId', $id)->name('unit');
    Route::get('/units/{itemUnitId}/change', [ShowUnitForm::class, 'change'])->where('itemUnitId', $id)->name('unit.edit');
    Route::patch('/units/{itemUnitId}', [SaveUnit::class, 'change'])->where('itemUnitId', $id)->name('unit.change');
    Route::delete('/units/{itemUnitId}', RetireUnit::class)->where('itemUnitId', $id)->name('unit.retire');
    Route::post('/units/{itemUnitId}/releases', ConfirmUnitEmpty::class)->where('itemUnitId', $id)->name('unit.empty');
    Route::get('/{itemId}/change', ShowItemForm::class)->where('itemId', $id)->name('edit');
    Route::patch('/{itemId}', SaveItem::class)->where('itemId', $id)->name('change');
    Route::get('/{itemId}/units', ListItemUnits::class)->where('itemId', $id)->name('units');
    Route::get('/{itemId}/units/new', [ShowUnitForm::class, 'add'])->where('itemId', $id)->name('units.new');
    Route::post('/{itemId}/units', [SaveUnit::class, 'add'])->where('itemId', $id)->name('units.add');
});

Route::prefix('admin/people/{personId}/services')->middleware(RequireSignIn::ALIAS)->where(['personId' => $id])->name('admin.people.items.')->group(function (): void {
    Route::get('/new', ShowAssignItem::class)->name('create');
    Route::post('/', AssignItem::class)->name('store');
});
