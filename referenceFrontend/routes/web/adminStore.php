<?php

/*
 * The admin's Store (docs/design.md SVC-1 to SVC-15, POR-20, ADM-1): the list of items; the units board; the new item's page
 * and making it; one item's page, which is its form, and its save, with its pictures, its units, its recurring
 * items and its waitlist; the form that adds a picture and adding it, making one first and removing one, each
 * drawn from its public address (routes/web/publicPictures.php); the form that adds a unit; a unit's page,
 * which is its form, and its save, retiring it and confirming it was emptied; one recurring item's page and
 * ending it; and assigning a person an item, from the person's page. Every route passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Store\AddItemPicture;
use App\Http\Controllers\Admin\Store\AssignItem;
use App\Http\Controllers\Admin\Store\ChangeItem;
use App\Http\Controllers\Admin\Store\ConfirmUnitEmpty;
use App\Http\Controllers\Admin\Store\EndRecurringItem;
use App\Http\Controllers\Admin\Store\ListItems;
use App\Http\Controllers\Admin\Store\MakeItemPictureFirst;
use App\Http\Controllers\Admin\Store\RemoveItemPicture;
use App\Http\Controllers\Admin\Store\RetireUnit;
use App\Http\Controllers\Admin\Store\SaveItem;
use App\Http\Controllers\Admin\Store\SaveUnit;
use App\Http\Controllers\Admin\Store\ShowAddItemPicture;
use App\Http\Controllers\Admin\Store\ShowAssignItem;
use App\Http\Controllers\Admin\Store\ShowItem;
use App\Http\Controllers\Admin\Store\ShowRecurringItem;
use App\Http\Controllers\Admin\Store\ShowUnit;
use App\Http\Controllers\Admin\Store\ShowUnitForm;
use App\Http\Controllers\Admin\Store\ShowUnitsBoard;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/store')->middleware(RequireSignIn::ALIAS)->name('admin.store.')->group(function () use ($id): void {
    Route::get('/', ListItems::class)->name('index');
    Route::get('/new', [ShowItem::class, 'create'])->name('new');
    Route::post('/', SaveItem::class)->name('add');
    Route::get('/units', ShowUnitsBoard::class)->name('units');
    Route::get('/recurring/{recurringItemId}', ShowRecurringItem::class)->where('recurringItemId', $id)->name('recurring');
    Route::put('/recurring/{recurringItemId}/ending', EndRecurringItem::class)->where('recurringItemId', $id)->name('recurring.end');
    Route::get('/units/{itemUnitId}', ShowUnit::class)->where('itemUnitId', $id)->name('unit');
    Route::patch('/units/{itemUnitId}', [SaveUnit::class, 'change'])->where('itemUnitId', $id)->name('unit.change');
    Route::delete('/units/{itemUnitId}', RetireUnit::class)->where('itemUnitId', $id)->name('unit.retire');
    Route::post('/units/{itemUnitId}/releases', ConfirmUnitEmpty::class)->where('itemUnitId', $id)->name('unit.empty');
    Route::get('/{itemId}', ShowItem::class)->where('itemId', $id)->name('show');
    Route::patch('/{itemId}', ChangeItem::class)->where('itemId', $id)->name('change');
    Route::get('/{itemId}/units/new', [ShowUnitForm::class, 'add'])->where('itemId', $id)->name('units.new');
    Route::post('/{itemId}/units', [SaveUnit::class, 'add'])->where('itemId', $id)->name('units.add');
    Route::get('/{itemId}/pictures/new', ShowAddItemPicture::class)->where('itemId', $id)->name('pictures.new');
    Route::post('/{itemId}/pictures', AddItemPicture::class)->where('itemId', $id)->name('pictures.add');
    Route::put('/{itemId}/pictures/{itemPictureId}/first', MakeItemPictureFirst::class)->where(['itemId' => $id, 'itemPictureId' => $id])->name('pictures.first');
    Route::delete('/{itemId}/pictures/{itemPictureId}', RemoveItemPicture::class)->where(['itemId' => $id, 'itemPictureId' => $id])->name('pictures.remove');
});

Route::prefix('admin/people/{personId}/recurring-items')->middleware(RequireSignIn::ALIAS)->where(['personId' => $id])->name('admin.people.items.')->group(function (): void {
    Route::get('/new', ShowAssignItem::class)->name('create');
    Route::post('/', AssignItem::class)->name('store');
});
