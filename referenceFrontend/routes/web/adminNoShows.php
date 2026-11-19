<?php

/*
 * The admin's no-shows (docs/design.md EVT-21): the list of blocks from registering, one block with the
 * person's no-shows and blocks, approving, declining or ending a block, and excusing a no-show or clearing
 * its excuse; and one appeal of a no-show (EVT-22), with Decline. App\Providers\NoShowsAdminServiceProvider adds the menu entry and registers the list.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\NoShows\ApproveBlock;
use App\Http\Controllers\Admin\NoShows\ClearNoShowExcuse;
use App\Http\Controllers\Admin\NoShows\DeclineAppeal;
use App\Http\Controllers\Admin\NoShows\DeclineBlock;
use App\Http\Controllers\Admin\NoShows\EndBlock;
use App\Http\Controllers\Admin\NoShows\ExcuseNoShow;
use App\Http\Controllers\Admin\NoShows\ListBlocks;
use App\Http\Controllers\Admin\NoShows\ShowAppeal;
use App\Http\Controllers\Admin\NoShows\ShowBlock;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/noShows')->middleware(RequireSignIn::ALIAS)->name('admin.noShows.')->group(function () use ($id): void {
    Route::get('/', ListBlocks::class)->name('index');
    Route::put('/registrations/{eventRegistrationId}/excuse', ExcuseNoShow::class)->where('eventRegistrationId', $id)->name('excuse');
    Route::delete('/registrations/{eventRegistrationId}/excuse', ClearNoShowExcuse::class)->where('eventRegistrationId', $id)->name('excuse.clear');
    Route::get('/appeals/{noShowAppealId}', ShowAppeal::class)->where('noShowAppealId', $id)->name('appeal');
    Route::post('/appeals/{noShowAppealId}/decline', DeclineAppeal::class)->where('noShowAppealId', $id)->name('appeal.decline');
    Route::get('/{registrationBlockId}', ShowBlock::class)->where('registrationBlockId', $id)->name('show');
    Route::post('/{registrationBlockId}/approval', ApproveBlock::class)->where('registrationBlockId', $id)->name('approval');
    Route::post('/{registrationBlockId}/decline', DeclineBlock::class)->where('registrationBlockId', $id)->name('decline');
    Route::put('/{registrationBlockId}/end', EndBlock::class)->where('registrationBlockId', $id)->name('end');
});
