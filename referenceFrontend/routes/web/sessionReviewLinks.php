<?php

/*
 * The pages the link in the notice that asks for a session review opens (docs/design.md EVT-47, SEC-32): the
 * landing at /sessionReviews/open, whose query carries the link's secret once, as the server writes the
 * link, which is exchanged and sent on; the review's page, with Send review; the press that sends it; Add
 * picture, its page of its own, Remove and each picture's thumbnail, while the review is unsent; and
 * the page that says the link can't be used any more. No route asks a sign-in: the link's token is the
 * credential, and a call from these pages carries it and never a signed-in person's token.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Reviews\AddSessionReviewLinkPicture;
use App\Http\Controllers\Public\Reviews\OpenSessionReviewLink;
use App\Http\Controllers\Public\Reviews\RemoveSessionReviewLinkPicture;
use App\Http\Controllers\Public\Reviews\SendSessionReviewLink;
use App\Http\Controllers\Public\Reviews\ShowAddSessionReviewLinkPicture;
use App\Http\Controllers\Public\Reviews\ShowSessionReviewLink;
use App\Http\Controllers\Public\Reviews\ShowSessionReviewLinkNotWorking;
use App\Http\Controllers\Public\Reviews\ShowSessionReviewLinkPicture;
use Illuminate\Support\Facades\Route;

$id = ['sessionReviewId' => '[A-Za-z0-9]{22,64}', 'sessionReviewPictureId' => '[A-Za-z0-9]{22,64}'];

Route::prefix('sessionReviews')->name('sessionReviewLinks.')->group(function () use ($id): void {
    Route::get('/open', OpenSessionReviewLink::class)->name('open');
    Route::get('/notWorking', ShowSessionReviewLinkNotWorking::class)->name('notWorking');
    Route::get('/{sessionReviewId}', ShowSessionReviewLink::class)->where($id)->name('show');
    Route::post('/{sessionReviewId}', SendSessionReviewLink::class)->where($id)->name('send');
    Route::get('/{sessionReviewId}/pictures/new', ShowAddSessionReviewLinkPicture::class)->where($id)->name('pictures.new');
    Route::post('/{sessionReviewId}/pictures', AddSessionReviewLinkPicture::class)->where($id)->name('pictures.add');
    Route::get('/{sessionReviewId}/pictures/{sessionReviewPictureId}', ShowSessionReviewLinkPicture::class)->where($id)->name('pictures.show');
    Route::delete('/{sessionReviewId}/pictures/{sessionReviewPictureId}', RemoveSessionReviewLinkPicture::class)->where($id)->name('pictures.remove');
});
