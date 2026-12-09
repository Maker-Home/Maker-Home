<?php

/*
 * The member's pages of classes (docs/design.md EVT-17, POR-8), behind the sign-in door: the page of the
 * courses a person can come to with their requests, a course's page with the form that asks for a class
 * of it and the own page of each picture of its gallery, the form of a suggestion, the messages about a
 * suggestion with the stewards of its area, and Withdraw. App\Providers\PortalClassesServiceProvider adds the
 * menu's entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Classes\RequestCourseClass;
use App\Http\Controllers\Portal\Classes\SendSuggestionMessage;
use App\Http\Controllers\Portal\Classes\ShowClasses;
use App\Http\Controllers\Portal\Classes\ShowCourse;
use App\Http\Controllers\Portal\Classes\ShowCoursePicture;
use App\Http\Controllers\Portal\Classes\ShowSuggestClass;
use App\Http\Controllers\Portal\Classes\ShowSuggestionMessages;
use App\Http\Controllers\Portal\Classes\SuggestClass;
use App\Http\Controllers\Portal\Classes\WithdrawClassRequest;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.')->group(function () use ($id): void {
    Route::get('/classes', ShowClasses::class)->name('classes');
    Route::get('/classes/suggest', ShowSuggestClass::class)->name('classes.suggest');
    Route::post('/classes/suggestions', SuggestClass::class)->name('classes.suggestions');
    Route::delete('/classes/requests/{classRequestId}', WithdrawClassRequest::class)->where('classRequestId', $id)->name('classes.withdraw');
    Route::get('/classes/suggestions/{classRequestId}/messages', ShowSuggestionMessages::class)->where('classRequestId', $id)->name('classes.suggestions.messages');
    Route::post('/classes/suggestions/{classRequestId}/messages', SendSuggestionMessage::class)->where('classRequestId', $id)->name('classes.suggestions.messages.send');
    Route::get('/classes/{courseId}', ShowCourse::class)->where('courseId', $id)->name('classes.course');
    Route::post('/classes/{courseId}/requests', RequestCourseClass::class)->where('courseId', $id)->name('classes.request');
    Route::get('/classes/{courseId}/pictures/{classReviewPictureId}', ShowCoursePicture::class)->where(['courseId' => $id, 'classReviewPictureId' => $id])->name('classes.picture');
});
