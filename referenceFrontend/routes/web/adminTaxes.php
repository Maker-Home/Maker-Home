<?php

/*
 * The admin's tax table (docs/design.md PAY-65 to PAY-72): the classes with their rates, the class of each
 * type of invoice line and of each service, and the forms that add a class, edit one, add a rate, and put
 * a type of line or a service in a class.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Money\Taxes\AddTaxClass;
use App\Http\Controllers\Admin\Money\Taxes\AddTaxRate;
use App\Http\Controllers\Admin\Money\Taxes\EditTaxClass;
use App\Http\Controllers\Admin\Money\Taxes\SetLineTypeClass;
use App\Http\Controllers\Admin\Money\Taxes\SetServiceClass;
use App\Http\Controllers\Admin\Money\Taxes\ShowAddTaxClass;
use App\Http\Controllers\Admin\Money\Taxes\ShowAddTaxRate;
use App\Http\Controllers\Admin\Money\Taxes\ShowEditTaxClass;
use App\Http\Controllers\Admin\Money\Taxes\ShowSetLineTypeClass;
use App\Http\Controllers\Admin\Money\Taxes\ShowSetServiceClass;
use App\Http\Controllers\Admin\Money\Taxes\ShowTaxTable;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';
$key = '[a-z][A-Za-z0-9]{0,39}';

Route::prefix('admin/taxes')->middleware(RequireSignIn::ALIAS)->name('admin.taxes.')->group(function () use ($id, $key): void {
    Route::get('/', ShowTaxTable::class)->name('index');
    Route::get('/classes/new', ShowAddTaxClass::class)->name('classes.create');
    Route::post('/classes', AddTaxClass::class)->name('classes.store');
    Route::get('/classes/{taxClassKey}/edit', ShowEditTaxClass::class)->where('taxClassKey', $key)->name('classes.edit');
    Route::post('/classes/{taxClassKey}', EditTaxClass::class)->where('taxClassKey', $key)->name('classes.update');
    Route::get('/classes/{taxClassKey}/rates/new', ShowAddTaxRate::class)->where('taxClassKey', $key)->name('rates.create');
    Route::post('/classes/{taxClassKey}/rates', AddTaxRate::class)->where('taxClassKey', $key)->name('rates.store');
    Route::get('/lineTypes/{lineType}/edit', ShowSetLineTypeClass::class)->where('lineType', $key)->name('lineTypes.edit');
    Route::post('/lineTypes/{lineType}', SetLineTypeClass::class)->where('lineType', $key)->name('lineTypes.update');
    Route::get('/services/{serviceId}/edit', ShowSetServiceClass::class)->where('serviceId', $id)->name('services.edit');
    Route::post('/services/{serviceId}', SetServiceClass::class)->where('serviceId', $id)->name('services.update');
});
