<?php

/*
 * The operations of the announcements tag (docs/design.md MSG-12): a title and a body shown on the homes from
 * its start to its end, and sent once beyond them at its start, where that is ticked, by one broadcast. Anyone may read and
 * list them, and is given what they may read. Posting, changing and retiring ask the permission to send a
 * broadcast held with no limit to a mailing list, which the layer asks for every record of an operation whose
 * path names none, so a holding limited to one list posts nothing. Posting and changing ask a recent
 * reauthentication, as a broadcast's send does, since each may order the send; posting an idempotency key, so a repeat sends nothing twice; a change and a retire
 * take the announcement's version tag in If-Match (API-26). Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Announcements\ChangeAnnouncement;
use App\Http\Controllers\Api\Announcements\ListAnnouncements;
use App\Http\Controllers\Api\Announcements\PostAnnouncement;
use App\Http\Controllers\Api\Announcements\ReadAnnouncement;
use App\Http\Controllers\Api\Announcements\ReadAnnouncementNeighbors;
use App\Http\Controllers\Api\Announcements\RetireAnnouncement;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

$read = [
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
];
$write = [
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/announcements', [ListAnnouncements::class, '__invoke'])->middleware([
    ...$read, AlsoAsks::using('messages.broadcast.view'),
    // The scheduled or the ended ones alone are taken only from a caller who reads every broadcast.
    DeclareRefusals::using(RefusalCode::PermissionMissing),
]);
Route::post('/announcements', [PostAnnouncement::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ChannelUnsupported, RefusalCode::SettingsNeeded, RefusalCode::UnknownReference, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // An announcement is posted, and sent, once, however often the call is sent.
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/announcements/{announcementId}', [ReadAnnouncement::class, '__invoke'])->middleware([
    ...$read, AlsoAsks::using('messages.broadcast.view'),
    // One the caller may not read is refused naming the permission to read every broadcast.
    DeclareRefusals::using(RefusalCode::PermissionMissing),
]);
// An announcement's place in the list of announcements, read as the list is: anyone steps through what the list
// gives them, the scheduled or the ended ones alone refused as the list refuses them, and an announcement the
// caller may not read is refused as reading it is (ADM-1).
Route::get('/announcements/{announcementId}/neighbors', [ReadAnnouncementNeighbors::class, '__invoke'])->middleware([
    ...$read, AlsoAsks::using('messages.broadcast.view'),
    DeclareRefusals::using(RefusalCode::PermissionMissing),
]);
Route::patch('/announcements/{announcementId}', [ChangeAnnouncement::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    // A change may write the broadcast again and order its send, so it asks what a broadcast's send asks.
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    // A change while it is scheduled orders its broadcast's send again, which the broadcasts part may refuse.
    DeclareRefusals::using(RefusalCode::AnnouncementEnded, RefusalCode::ChannelUnsupported, RefusalCode::SettingsNeeded, RefusalCode::PermissionMissing),
    RequireIfMatch::of('announcementId'),
]);
Route::delete('/announcements/{announcementId}', [RetireAnnouncement::class, '__invoke'])->middleware([
    ...$write,
    RequireIfMatch::of('announcementId'),
]);
