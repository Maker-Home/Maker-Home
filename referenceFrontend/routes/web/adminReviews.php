<?php

/*
 * The admin's session reviews (docs/design.md EVT-47, ADM-1): the list of reviews, and one review to read,
 * which the list opens in the modal. App\Providers\SessionReviewsAdminServiceProvider adds the menu entry and
 * registers the list.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Reviews\ApproveSessionReviewPicture;
use App\Http\Controllers\Admin\Reviews\ListSessionReviews;
use App\Http\Controllers\Admin\Reviews\RemoveSessionReviewPicture;
use App\Http\Controllers\Admin\Reviews\ShowSessionReview;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/reviews')->middleware(RequireSignIn::ALIAS)->name('admin.reviews.')->group(function (): void {
    Route::get('/', ListSessionReviews::class)->name('index');
    Route::get('/{sessionReviewId}', ShowSessionReview::class)->where('sessionReviewId', '[A-Za-z0-9]{22,64}')->name('show');
    Route::post('/{sessionReviewId}/pictures/{sessionReviewPictureId}/approve', ApproveSessionReviewPicture::class)->where(['sessionReviewId' => '[A-Za-z0-9]{22,64}', 'sessionReviewPictureId' => '[A-Za-z0-9]{22,64}'])->name('pictures.approve');
    Route::delete('/{sessionReviewId}/pictures/{sessionReviewPictureId}', RemoveSessionReviewPicture::class)->where(['sessionReviewId' => '[A-Za-z0-9]{22,64}', 'sessionReviewPictureId' => '[A-Za-z0-9]{22,64}'])->name('pictures.remove');
});
