<?php

/*
 * The admin's class reviews (docs/design.md EVT-47, ADM-1): the list of reviews, and one review to read,
 * which the list opens in the modal. App\Providers\ClassReviewsAdminServiceProvider adds the menu entry and
 * registers the list.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\ClassReviews\ApproveClassReviewPicture;
use App\Http\Controllers\Admin\ClassReviews\ListClassReviews;
use App\Http\Controllers\Admin\ClassReviews\RemoveClassReviewPicture;
use App\Http\Controllers\Admin\ClassReviews\ShowClassReview;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/classReviews')->middleware(RequireSignIn::ALIAS)->name('admin.classReviews.')->group(function (): void {
    Route::get('/', ListClassReviews::class)->name('index');
    Route::get('/{classReviewId}', ShowClassReview::class)->where('classReviewId', '[A-Za-z0-9]{22,64}')->name('show');
    Route::post('/{classReviewId}/pictures/{classReviewPictureId}/approve', ApproveClassReviewPicture::class)->where(['classReviewId' => '[A-Za-z0-9]{22,64}', 'classReviewPictureId' => '[A-Za-z0-9]{22,64}'])->name('pictures.approve');
    Route::delete('/{classReviewId}/pictures/{classReviewPictureId}', RemoveClassReviewPicture::class)->where(['classReviewId' => '[A-Za-z0-9]{22,64}', 'classReviewPictureId' => '[A-Za-z0-9]{22,64}'])->name('pictures.remove');
});
