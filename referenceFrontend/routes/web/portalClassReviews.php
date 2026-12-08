<?php

/*
 * The person's page of the review their registration was asked for (docs/design.md EVT-47), which My
 * registrations leads to: the page, Send review, Withdraw permission to quote, and Add picture, its page of its
 * own and Remove on the card Pictures from the class, each with the person's
 * own token. Every route here passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\ClassReviews\AddClassReviewPicture;
use App\Http\Controllers\Portal\ClassReviews\RemoveClassReviewPicture;
use App\Http\Controllers\Portal\ClassReviews\SendClassReview;
use App\Http\Controllers\Portal\ClassReviews\ShowAddClassReviewPicture;
use App\Http\Controllers\Portal\ClassReviews\ShowClassReview;
use App\Http\Controllers\Portal\ClassReviews\WithdrawQuotePermission;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$ids = ['eventRegistrationId' => '[A-Za-z0-9]{22,64}', 'classReviewId' => '[A-Za-z0-9]{22,64}', 'classReviewPictureId' => '[A-Za-z0-9]{22,64}'];

Route::prefix('portal/registrations/{eventRegistrationId}/review')->middleware(RequireSignIn::ALIAS)->name('portal.classReview.')->group(function () use ($ids): void {
    Route::get('/', ShowClassReview::class)->where($ids)->name('show');
    Route::post('/{classReviewId}', SendClassReview::class)->where($ids)->name('send');
    Route::patch('/{classReviewId}', WithdrawQuotePermission::class)->where($ids)->name('withdraw');
    Route::get('/{classReviewId}/pictures/new', ShowAddClassReviewPicture::class)->where($ids)->name('pictures.new');
    Route::post('/{classReviewId}/pictures', AddClassReviewPicture::class)->where($ids)->name('pictures.add');
    Route::delete('/{classReviewId}/pictures/{classReviewPictureId}', RemoveClassReviewPicture::class)->where($ids)->name('pictures.remove');
});
