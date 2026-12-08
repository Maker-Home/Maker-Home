<?php

/*
 * The pages the link in the notice that asks for a class review opens (docs/design.md EVT-47, SEC-32): the
 * landing at /classReviews/open, whose query carries the link's secret once, as the server writes the
 * link, which is exchanged and sent on; the review's page, with Send review; the press that sends it; Add
 * picture, its page of its own, Remove and each picture's thumbnail, while the review is unsent; and
 * the page that says the link can't be used any more. No route asks a sign-in: the link's token is the
 * credential, and a call from these pages carries it and never a signed-in person's token.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\ClassReviews\AddClassReviewLinkPicture;
use App\Http\Controllers\Public\ClassReviews\OpenClassReviewLink;
use App\Http\Controllers\Public\ClassReviews\RemoveClassReviewLinkPicture;
use App\Http\Controllers\Public\ClassReviews\SendClassReviewLink;
use App\Http\Controllers\Public\ClassReviews\ShowAddClassReviewLinkPicture;
use App\Http\Controllers\Public\ClassReviews\ShowClassReviewLink;
use App\Http\Controllers\Public\ClassReviews\ShowClassReviewLinkNotWorking;
use App\Http\Controllers\Public\ClassReviews\ShowClassReviewLinkPicture;
use Illuminate\Support\Facades\Route;

$id = ['classReviewId' => '[A-Za-z0-9]{22,64}', 'classReviewPictureId' => '[A-Za-z0-9]{22,64}'];

Route::prefix('classReviews')->name('classReviewLinks.')->group(function () use ($id): void {
    Route::get('/open', OpenClassReviewLink::class)->name('open');
    Route::get('/notWorking', ShowClassReviewLinkNotWorking::class)->name('notWorking');
    Route::get('/{classReviewId}', ShowClassReviewLink::class)->where($id)->name('show');
    Route::post('/{classReviewId}', SendClassReviewLink::class)->where($id)->name('send');
    Route::get('/{classReviewId}/pictures/new', ShowAddClassReviewLinkPicture::class)->where($id)->name('pictures.new');
    Route::post('/{classReviewId}/pictures', AddClassReviewLinkPicture::class)->where($id)->name('pictures.add');
    Route::get('/{classReviewId}/pictures/{classReviewPictureId}', ShowClassReviewLinkPicture::class)->where($id)->name('pictures.show');
    Route::delete('/{classReviewId}/pictures/{classReviewPictureId}', RemoveClassReviewLinkPicture::class)->where($id)->name('pictures.remove');
});
