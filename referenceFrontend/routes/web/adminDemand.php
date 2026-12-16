<?php

/*
 * Class demand on the admin's side (docs/design.md EVT-17, EVT-18, EVT-20, EVT-41, REP-10): its four
 * tabs, Demand, Suggestions, Offers and Applications; the people interested in one program, opened from
 * its row of Demand and no tab; closing a request with a reason; putting a
 * suggestion under a program, with its area; the messages about a suggestion; accepting or declining an offer to teach, an offer for a program from a form
 * of its own; and accepting or declining an instructor application.
 * App\Providers\DemandAdminServiceProvider adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Demand\AcceptApplication;
use App\Http\Controllers\Admin\Demand\AcceptOffer;
use App\Http\Controllers\Admin\Demand\CloseRequest;
use App\Http\Controllers\Admin\Demand\DeclineApplication;
use App\Http\Controllers\Admin\Demand\DeclineOffer;
use App\Http\Controllers\Admin\Demand\SendSuggestionMessage;
use App\Http\Controllers\Admin\Demand\SetProgram;
use App\Http\Controllers\Admin\Demand\ShowAcceptOffer;
use App\Http\Controllers\Admin\Demand\ShowApplications;
use App\Http\Controllers\Admin\Demand\ShowDemand;
use App\Http\Controllers\Admin\Demand\ShowOffers;
use App\Http\Controllers\Admin\Demand\ShowSessionRequests;
use App\Http\Controllers\Admin\Demand\ShowSetProgram;
use App\Http\Controllers\Admin\Demand\ShowSuggestionMessages;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/demand')->middleware(RequireSignIn::ALIAS)->name('admin.demand.')->group(function () use ($id): void {
    Route::get('/', ShowDemand::class)->name('index');
    Route::get('/requests', ShowSessionRequests::class)->name('requests');
    Route::get('/suggestions', ShowSessionRequests::class)->name('suggestions');
    Route::get('/offers', ShowOffers::class)->name('offers');
    Route::get('/applications', ShowApplications::class)->name('applications');
    Route::delete('/requests/{sessionRequestId}', CloseRequest::class)->where('sessionRequestId', $id)->name('requests.close');
    Route::get('/suggestions/{sessionRequestId}/program', ShowSetProgram::class)->where('sessionRequestId', $id)->name('suggestions.program');
    Route::patch('/suggestions/{sessionRequestId}/program', SetProgram::class)->where('sessionRequestId', $id)->name('suggestions.program.set');
    Route::get('/suggestions/{sessionRequestId}/messages', ShowSuggestionMessages::class)->where('sessionRequestId', $id)->name('suggestions.messages');
    Route::post('/suggestions/{sessionRequestId}/messages', SendSuggestionMessage::class)->where('sessionRequestId', $id)->name('suggestions.messages.send');
    Route::get('/offers/{teachingOfferId}/accept', ShowAcceptOffer::class)->where('teachingOfferId', $id)->name('offers.accept');
    Route::post('/offers/{teachingOfferId}/acceptance', AcceptOffer::class)->where('teachingOfferId', $id)->name('offers.acceptance');
    Route::post('/offers/{teachingOfferId}/decline', DeclineOffer::class)->where('teachingOfferId', $id)->name('offers.decline');
    Route::post('/applications/{instructorApplicationId}/acceptance', AcceptApplication::class)->where('instructorApplicationId', $id)->name('applications.acceptance');
    Route::post('/applications/{instructorApplicationId}/decline', DeclineApplication::class)->where('instructorApplicationId', $id)->name('applications.decline');
});
