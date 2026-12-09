<?php

/*
 * Class demand on the admin's side (docs/design.md EVT-17, EVT-18, EVT-20, EVT-41, REP-10): its four
 * tabs, Demand, Suggestions, Offers and Applications; the people interested in one course, opened from
 * its row of Demand and no tab; closing a request with a reason; putting a
 * suggestion under a course, with its area; the messages about a suggestion; accepting or declining an offer to teach, an offer for a course from a form
 * of its own; and accepting or declining an instructor application.
 * App\Providers\ClassDemandAdminServiceProvider adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\ClassDemand\AcceptApplication;
use App\Http\Controllers\Admin\ClassDemand\AcceptOffer;
use App\Http\Controllers\Admin\ClassDemand\CloseRequest;
use App\Http\Controllers\Admin\ClassDemand\DeclineApplication;
use App\Http\Controllers\Admin\ClassDemand\DeclineOffer;
use App\Http\Controllers\Admin\ClassDemand\SendSuggestionMessage;
use App\Http\Controllers\Admin\ClassDemand\SetCourse;
use App\Http\Controllers\Admin\ClassDemand\ShowAcceptOffer;
use App\Http\Controllers\Admin\ClassDemand\ShowApplications;
use App\Http\Controllers\Admin\ClassDemand\ShowClassRequests;
use App\Http\Controllers\Admin\ClassDemand\ShowDemand;
use App\Http\Controllers\Admin\ClassDemand\ShowOffers;
use App\Http\Controllers\Admin\ClassDemand\ShowSetCourse;
use App\Http\Controllers\Admin\ClassDemand\ShowSuggestionMessages;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/classDemand')->middleware(RequireSignIn::ALIAS)->name('admin.classDemand.')->group(function () use ($id): void {
    Route::get('/', ShowDemand::class)->name('index');
    Route::get('/requests', ShowClassRequests::class)->name('requests');
    Route::get('/suggestions', ShowClassRequests::class)->name('suggestions');
    Route::get('/offers', ShowOffers::class)->name('offers');
    Route::get('/applications', ShowApplications::class)->name('applications');
    Route::delete('/requests/{classRequestId}', CloseRequest::class)->where('classRequestId', $id)->name('requests.close');
    Route::get('/suggestions/{classRequestId}/course', ShowSetCourse::class)->where('classRequestId', $id)->name('suggestions.course');
    Route::patch('/suggestions/{classRequestId}/course', SetCourse::class)->where('classRequestId', $id)->name('suggestions.course.set');
    Route::get('/suggestions/{classRequestId}/messages', ShowSuggestionMessages::class)->where('classRequestId', $id)->name('suggestions.messages');
    Route::post('/suggestions/{classRequestId}/messages', SendSuggestionMessage::class)->where('classRequestId', $id)->name('suggestions.messages.send');
    Route::get('/offers/{teachingOfferId}/accept', ShowAcceptOffer::class)->where('teachingOfferId', $id)->name('offers.accept');
    Route::post('/offers/{teachingOfferId}/acceptance', AcceptOffer::class)->where('teachingOfferId', $id)->name('offers.acceptance');
    Route::post('/offers/{teachingOfferId}/decline', DeclineOffer::class)->where('teachingOfferId', $id)->name('offers.decline');
    Route::post('/applications/{instructorApplicationId}/acceptance', AcceptApplication::class)->where('instructorApplicationId', $id)->name('applications.acceptance');
    Route::post('/applications/{instructorApplicationId}/decline', DeclineApplication::class)->where('instructorApplicationId', $id)->name('applications.decline');
});
