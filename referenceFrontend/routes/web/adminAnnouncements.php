<?php

/*
 * The admin screens of announcements (docs/design.md MSG-12), under /admin/announcements behind the
 * sign-in door: the list; New announcement, a page that is its form; its review, a page of its own that
 * names each tick before anything is sent; the post, sent to the New page's own address, so the dialog
 * that confirms it is the person is drawn over that page and its answer sends the review's form again;
 * an announcement's page, which is its form, saved to its own address for the same reason; and its
 * Delete. Whether the person may use them is the API's answer.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Announcements\ChangeAnnouncement;
use App\Http\Controllers\Admin\Announcements\ListAnnouncements;
use App\Http\Controllers\Admin\Announcements\PostAnnouncement;
use App\Http\Controllers\Admin\Announcements\RetireAnnouncement;
use App\Http\Controllers\Admin\Announcements\ReviewAnnouncement;
use App\Http\Controllers\Admin\Announcements\ShowAnnouncement;
use App\Http\Controllers\Admin\Announcements\ShowAnnouncementForm;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/announcements')->middleware(RequireSignIn::ALIAS)->name('admin.announcements.')->group(function () use ($id): void {
    Route::get('/', ListAnnouncements::class)->name('index');
    Route::get('/new', ShowAnnouncementForm::class)->name('create');
    Route::post('/review', ReviewAnnouncement::class)->name('review');
    Route::post('/new', PostAnnouncement::class)->name('store');
    Route::get('/{announcementId}', ShowAnnouncement::class)->where('announcementId', $id)->name('show');
    Route::patch('/{announcementId}', ChangeAnnouncement::class)->where('announcementId', $id)->name('change');
    Route::delete('/{announcementId}', RetireAnnouncement::class)->where('announcementId', $id)->name('retire');
});
