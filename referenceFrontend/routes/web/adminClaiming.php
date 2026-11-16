<?php

/*
 * The admin pages of claiming (docs/design.md MIG-4, W-72): where each person the move brought stands,
 * sending one person the link, and a run of invitations, counted first and then sent.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Claiming\ListClaimStates;
use App\Http\Controllers\Admin\Claiming\SendClaimInvitation;
use App\Http\Controllers\Admin\Claiming\ShowClaimRun;
use App\Http\Controllers\Admin\Claiming\StartClaimRun;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/claiming')->middleware(RequireSignIn::ALIAS)->name('admin.claiming.')->group(function () use ($id): void {
    Route::get('/', ListClaimStates::class)->name('index');
    Route::post('/people/{personId}/invitation', SendClaimInvitation::class)->where('personId', $id)->name('invite');
    Route::get('/run', ShowClaimRun::class)->name('run');
    Route::post('/runs', StartClaimRun::class)->name('count');
    Route::post('/runs/real', [StartClaimRun::class, 'real'])->name('send');
});
