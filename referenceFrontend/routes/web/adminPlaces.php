<?php

/*
 * The admin pages of tools and areas (docs/design.md ACC-29, ACC-12): one set of controllers serves both,
 * each route saying which by its default `type`, and the acts of return to service and retire by `act`.
 * A tool's or an area's page is its form, saved by one Save: its own fields, its age rules (AGE-4), and an
 * area's weekly hours (ACC-16) and its own requirements, agreements signed and the ID check (ACC-30). A new
 * one is made on a page of its own.
 * A press made on the list or on one's page comes back to the page it was made on
 * (App\Http\Middleware\BackToPlaces).
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Places\ChangePlace;
use App\Http\Controllers\Admin\Places\ListPlaces;
use App\Http\Controllers\Admin\Places\MarkPlace;
use App\Http\Controllers\Admin\Places\PlaceAct;
use App\Http\Controllers\Admin\Places\SavePlace;
use App\Http\Controllers\Admin\Places\ShowMarkPlace;
use App\Http\Controllers\Admin\Places\ShowPlace;
use App\Http\Controllers\Admin\Places\ShowRetireArea;
use App\Http\Middleware\BackToPlaces;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

foreach (['tool' => 'tools', 'area' => 'areas'] as $type => $plural) {
    Route::prefix('admin/'.$plural)->middleware([RequireSignIn::ALIAS, BackToPlaces::class.':admin.'.$plural.'.'])->name('admin.'.$plural.'.')->group(function () use ($id, $type): void {
        Route::get('/', ListPlaces::class)->defaults('type', $type)->name('index');
        Route::get('/new', ShowPlace::class)->defaults('type', $type)->name('new');
        Route::post('/', SavePlace::class)->defaults('type', $type)->name('add');
        Route::get('/{placeId}', ShowPlace::class)->defaults('type', $type)->where('placeId', $id)->name('show');
        Route::patch('/{placeId}', ChangePlace::class)->defaults('type', $type)->where('placeId', $id)->name('change');
        Route::delete('/{placeId}', PlaceAct::class)->defaults('type', $type)->defaults('act', 'retire')->where('placeId', $id)->name('retire');
        if ($type === 'area') {
            Route::get('/{placeId}/delete', ShowRetireArea::class)->defaults('type', $type)->where('placeId', $id)->name('retire.confirm');
        }
        Route::get('/{placeId}/outOfService', ShowMarkPlace::class)->defaults('type', $type)->where('placeId', $id)->name('outOfService');
        Route::put('/{placeId}/outOfService', MarkPlace::class)->defaults('type', $type)->where('placeId', $id)->name('mark');
        Route::delete('/{placeId}/outOfService', PlaceAct::class)->defaults('type', $type)->defaults('act', 'returnToService')->where('placeId', $id)->name('returnToService');
    });
}
