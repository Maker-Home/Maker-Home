<?php

/*
 * The admin pages of tools and areas (docs/design.md ACC-29, ACC-12): one set of controllers serves both,
 * each route saying which by its default `type`, and the acts of return to service and retire by `act`.
 * An area alone has weekly hours of its own (ACC-16), and its own requirements, agreements signed and the
 * ID check, set whole beside its certifications (ACC-30).
 * A press made on the list or on one's page comes back to the page it was made on
 * (App\Http\Middleware\BackToPlaces).
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Places\ListPlaces;
use App\Http\Controllers\Admin\Places\MarkPlace;
use App\Http\Controllers\Admin\Places\PlaceAct;
use App\Http\Controllers\Admin\Places\SavePlace;
use App\Http\Controllers\Admin\Places\SetAgeLines;
use App\Http\Controllers\Admin\Places\SetAreaHours;
use App\Http\Controllers\Admin\Places\SetAreaRequirements;
use App\Http\Controllers\Admin\Places\ShowAgeLines;
use App\Http\Controllers\Admin\Places\ShowAreaHours;
use App\Http\Controllers\Admin\Places\ShowAreaRequirements;
use App\Http\Controllers\Admin\Places\ShowMarkPlace;
use App\Http\Controllers\Admin\Places\ShowPlace;
use App\Http\Controllers\Admin\Places\ShowPlaceForm;
use App\Http\Controllers\Admin\Places\ShowRetireArea;
use App\Http\Middleware\BackToPlaces;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

foreach (['tool' => 'tools', 'area' => 'areas'] as $type => $plural) {
    Route::prefix('admin/'.$plural)->middleware([RequireSignIn::ALIAS, BackToPlaces::class.':admin.'.$plural.'.'])->name('admin.'.$plural.'.')->group(function () use ($id, $type): void {
        Route::get('/', ListPlaces::class)->defaults('type', $type)->name('index');
        Route::get('/new', ShowPlaceForm::class)->defaults('type', $type)->name('new');
        Route::post('/', SavePlace::class)->defaults('type', $type)->name('add');
        Route::get('/{placeId}', ShowPlace::class)->defaults('type', $type)->where('placeId', $id)->name('show');
        Route::get('/{placeId}/edit', ShowPlaceForm::class)->defaults('type', $type)->where('placeId', $id)->name('edit');
        Route::patch('/{placeId}', SavePlace::class)->defaults('type', $type)->where('placeId', $id)->name('change');
        Route::delete('/{placeId}', PlaceAct::class)->defaults('type', $type)->defaults('act', 'retire')->where('placeId', $id)->name('retire');
        if ($type === 'area') {
            Route::get('/{placeId}/delete', ShowRetireArea::class)->defaults('type', $type)->where('placeId', $id)->name('retire.confirm');
        }
        Route::get('/{placeId}/outOfService', ShowMarkPlace::class)->defaults('type', $type)->where('placeId', $id)->name('outOfService');
        Route::put('/{placeId}/outOfService', MarkPlace::class)->defaults('type', $type)->where('placeId', $id)->name('mark');
        Route::delete('/{placeId}/outOfService', PlaceAct::class)->defaults('type', $type)->defaults('act', 'returnToService')->where('placeId', $id)->name('returnToService');
        Route::get('/{placeId}/ageLines/edit', ShowAgeLines::class)->defaults('type', $type)->where('placeId', $id)->name('ageLines.edit');
        Route::put('/{placeId}/ageLines', SetAgeLines::class)->defaults('type', $type)->where('placeId', $id)->name('ageLines.set');
        if ($type === 'area') {
            Route::get('/{placeId}/hours/edit', ShowAreaHours::class)->defaults('type', $type)->where('placeId', $id)->name('hours.edit');
            Route::put('/{placeId}/hours', SetAreaHours::class)->defaults('type', $type)->where('placeId', $id)->name('hours.set');
            Route::get('/{placeId}/requirements/edit', ShowAreaRequirements::class)->defaults('type', $type)->where('placeId', $id)->name('requirements.edit');
            Route::put('/{placeId}/requirements', SetAreaRequirements::class)->defaults('type', $type)->where('placeId', $id)->name('requirements.set');
        }
    });
}
