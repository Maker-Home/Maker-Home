<?php

/*
 * The person's page of the review their registration was asked for (docs/design.md EVT-47), which My
 * registrations leads to: the page, Send review, Withdraw permission to quote, and Add picture, its page of its
 * own and Remove on the card Pictures from the class, each with the person's
 * own token. Every route here passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Reviews\AddSessionReviewPicture;
use App\Http\Controllers\Portal\Reviews\RemoveSessionReviewPicture;
use App\Http\Controllers\Portal\Reviews\SendSessionReview;
use App\Http\Controllers\Portal\Reviews\ShowAddSessionReviewPicture;
use App\Http\Controllers\Portal\Reviews\ShowSessionReview;
use App\Http\Controllers\Portal\Reviews\WithdrawQuotePermission;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$ids = ['registrationId' => '[A-Za-z0-9]{22,64}', 'sessionReviewId' => '[A-Za-z0-9]{22,64}', 'sessionReviewPictureId' => '[A-Za-z0-9]{22,64}'];

Route::prefix('portal/registrations/{registrationId}/review')->middleware(RequireSignIn::ALIAS)->name('portal.sessionReview.')->group(function () use ($ids): void {
    Route::get('/', ShowSessionReview::class)->where($ids)->name('show');
    Route::post('/{sessionReviewId}', SendSessionReview::class)->where($ids)->name('send');
    Route::patch('/{sessionReviewId}', WithdrawQuotePermission::class)->where($ids)->name('withdraw');
    Route::get('/{sessionReviewId}/pictures/new', ShowAddSessionReviewPicture::class)->where($ids)->name('pictures.new');
    Route::post('/{sessionReviewId}/pictures', AddSessionReviewPicture::class)->where($ids)->name('pictures.add');
    Route::delete('/{sessionReviewId}/pictures/{sessionReviewPictureId}', RemoveSessionReviewPicture::class)->where($ids)->name('pictures.remove');
});
