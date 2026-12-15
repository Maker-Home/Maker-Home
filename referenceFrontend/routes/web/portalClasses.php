<?php

/*
 * The member's pages of classes (docs/design.md EVT-17, POR-8), behind the sign-in door: the page of the
 * programs a person can come to with their requests, a program's page with the form that asks for a class
 * of it and the own page of each picture of its gallery, the form of a suggestion, the messages about a
 * suggestion with the stewards of its area, and Withdraw. App\Providers\PortalClassesServiceProvider adds the
 * menu's entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Classes\RequestSession;
use App\Http\Controllers\Portal\Classes\SendSuggestionMessage;
use App\Http\Controllers\Portal\Classes\ShowClasses;
use App\Http\Controllers\Portal\Classes\ShowProgram;
use App\Http\Controllers\Portal\Classes\ShowProgramPicture;
use App\Http\Controllers\Portal\Classes\ShowSuggestionMessages;
use App\Http\Controllers\Portal\Classes\ShowSuggestProgram;
use App\Http\Controllers\Portal\Classes\SuggestProgram;
use App\Http\Controllers\Portal\Classes\WithdrawSessionRequest;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.')->group(function () use ($id): void {
    Route::get('/classes', ShowClasses::class)->name('classes');
    Route::get('/classes/suggest', ShowSuggestProgram::class)->name('classes.suggest');
    Route::post('/classes/suggestions', SuggestProgram::class)->name('classes.suggestions');
    Route::delete('/classes/requests/{sessionRequestId}', WithdrawSessionRequest::class)->where('sessionRequestId', $id)->name('classes.withdraw');
    Route::get('/classes/suggestions/{sessionRequestId}/messages', ShowSuggestionMessages::class)->where('sessionRequestId', $id)->name('classes.suggestions.messages');
    Route::post('/classes/suggestions/{sessionRequestId}/messages', SendSuggestionMessage::class)->where('sessionRequestId', $id)->name('classes.suggestions.messages.send');
    Route::get('/classes/{programId}', ShowProgram::class)->where('programId', $id)->name('classes.program');
    Route::post('/classes/{programId}/requests', RequestSession::class)->where('programId', $id)->name('classes.request');
    Route::get('/classes/{programId}/pictures/{sessionReviewPictureId}', ShowProgramPicture::class)->where(['programId' => $id, 'sessionReviewPictureId' => $id])->name('classes.picture');
});
