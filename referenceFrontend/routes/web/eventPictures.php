<?php

/*
 * An event's picture (docs/design.md EVT-42), at three addresses. The first is the one the server hands to
 * each place an event is posted, and the one a visitor's event page, the Open Graph tags and a visitor's
 * calendar draw: it is fetched by outside places and by people who are not signed in, so it stands outside the steps of
 * the web group, which every file here is loaded under (bootstrap/app.php), starts and reads no session
 * and no sign-in, sets no cookie, and reads the picture as nobody
 * (App\Http\Controllers\Public\Events\ShowEventPicture). The second is the admin's, read by the admin's own
 * session, which gives any event's picture to a person the server says may see every event, a draft's
 * among them (App\Http\Controllers\Admin\Events\ShowEventPicture). The third is a signed-in person's,
 * which their pages draw, read by their own session, so a member is given the picture of an event for
 * members; a browser with nobody signed in is answered not found there
 * (App\Http\Controllers\Portal\Events\ShowEventPicture). A canceled event, which offers no
 * Edit, has its picture removed from its page (App\Http\Controllers\Admin\Events\RemoveEventPicture).
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Events\RemoveEventPicture;
use App\Http\Controllers\Admin\Events\ShowEventPicture as ShowManagedEventPicture;
use App\Http\Controllers\Portal\Events\ShowEventPicture as ShowPersonsEventPicture;
use App\Http\Controllers\Public\Events\ShowEventPicture;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$eventId = '[A-Za-z0-9]{22,64}';
$pictureId = '[A-Za-z0-9]{22}';

Route::get('/events/{eventId}/pictures/{eventPictureId}', ShowEventPicture::class)->where(['eventId' => $eventId, 'eventPictureId' => $pictureId])
    ->withoutMiddleware('web')->name('events.picture');

Route::get('/portal/events/{eventId}/pictures/{eventPictureId}', ShowPersonsEventPicture::class)->where(['eventId' => $eventId, 'eventPictureId' => $pictureId])
    ->name('portal.events.picture');

Route::get('/admin/events/{eventId}/pictures/{eventPictureId}', ShowManagedEventPicture::class)->where(['eventId' => $eventId, 'eventPictureId' => $pictureId])
    ->middleware(RequireSignIn::ALIAS)->name('admin.events.picture');

Route::delete('/admin/events/{eventId}/picture', RemoveEventPicture::class)->where('eventId', $eventId)
    ->middleware(RequireSignIn::ALIAS)->name('admin.events.removePicture');
