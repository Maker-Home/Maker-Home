<?php

/*
 * The member's pages of classes (docs/design.md EVT-17, POR-8), behind the sign-in door: the page of the
 * programs a person can come to, the form that asks for a class of a program, whose page is the program's one
 * page (routes/web/publicClasses.php), the form of a suggestion, and Withdraw. App\Providers\PortalClassesServiceProvider adds the
 * menu's entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Classes\RequestSession;
use App\Http\Controllers\Portal\Classes\ShowClasses;
use App\Http\Controllers\Portal\Classes\ShowSuggestProgram;
use App\Http\Controllers\Portal\Classes\SuggestProgram;
use App\Http\Controllers\Portal\Classes\WithdrawSessionRequest;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.')->group(function () use ($id): void {
    Route::get('/classes', ShowClasses::class)->name('classes');
    Route::get('/classes/suggest', ShowSuggestProgram::class)->name('classes.suggest');
    Route::post('/classes/suggestions', SuggestProgram::class)->name('classes.suggestions');
    Route::delete('/classes/requests/{sessionRequestId}', WithdrawSessionRequest::class)->where('sessionRequestId', $id)->name('classes.withdraw');
    Route::post('/classes/{programId}/requests', RequestSession::class)->where('programId', $id)->name('classes.request');
});
