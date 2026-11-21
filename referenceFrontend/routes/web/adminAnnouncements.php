<?php

/*
 * The admin screens of announcements (docs/design.md MSG-12), under /admin/announcements behind the
 * sign-in door: the list, the form of a new one, its confirm, which names each tick before anything is
 * sent, the post, an announcement's page, the form that changes it, and its retire. Whether the person
 * may use them is the API's answer. The post asks for a recent reauthentication, and its form is sent
 * again after it.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Announcements\ChangeAnnouncement;
use App\Http\Controllers\Admin\Announcements\ListAnnouncements;
use App\Http\Controllers\Admin\Announcements\PostAnnouncement;
use App\Http\Controllers\Admin\Announcements\RetireAnnouncement;
use App\Http\Controllers\Admin\Announcements\ReviewAnnouncement;
use App\Http\Controllers\Admin\Announcements\ShowAnnouncement;
use App\Http\Controllers\Admin\Announcements\ShowAnnouncementEdit;
use App\Http\Controllers\Admin\Announcements\ShowAnnouncementForm;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/announcements')->middleware(RequireSignIn::ALIAS)->name('admin.announcements.')->group(function () use ($id): void {
    Route::get('/', ListAnnouncements::class)->name('index');
    Route::get('/new', ShowAnnouncementForm::class)->name('create');
    Route::post('/review', ReviewAnnouncement::class)->name('review');
    Route::post('/', PostAnnouncement::class)->name('store');
    Route::get('/{announcementId}', ShowAnnouncement::class)->where('announcementId', $id)->name('show');
    Route::get('/{announcementId}/edit', ShowAnnouncementEdit::class)->where('announcementId', $id)->name('edit');
    Route::patch('/{announcementId}', ChangeAnnouncement::class)->where('announcementId', $id)->name('change');
    Route::delete('/{announcementId}', RetireAnnouncement::class)->where('announcementId', $id)->name('retire');
});
