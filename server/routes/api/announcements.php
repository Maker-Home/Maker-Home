<?php

/*
 * The operations of the announcements tag (docs/design.md MSG-12): a title and a body shown on the homes
 * until it is retired, and sent once beyond them, where that is ticked, by one blast. Anyone may read and
 * list them, and is given what they may read. Posting, changing and retiring ask the permission to send a
 * blast held with no limit to a mailing list, which the layer asks for every record of an operation whose
 * path names none, so a holding limited to one list posts nothing. Posting asks a recent reauthentication,
 * as a blast's send does, and an idempotency key, so a repeat sends nothing twice; a change and a retire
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
use App\Http\Controllers\Api\Announcements\RetireAnnouncement;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

$read = [
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
];
$write = [
    CheckPermission::using(Permission::MessagesBlastSend),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/announcements', [ListAnnouncements::class, '__invoke'])->middleware([
    ...$read,
    // The retired ones alone are taken only from a caller who reads every blast.
    DeclareRefusals::using(RefusalCode::PermissionMissing),
]);
Route::post('/announcements', [PostAnnouncement::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesBlastSend),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NoWorkingChannel, RefusalCode::SettingsNeeded, RefusalCode::UnknownReference, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // An announcement is posted, and sent, once, however often the call is sent.
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/announcements/{announcementId}', [ReadAnnouncement::class, '__invoke'])->middleware($read);
Route::patch('/announcements/{announcementId}', [ChangeAnnouncement::class, '__invoke'])->middleware([
    ...$write,
    RequireIfMatch::of('announcementId'),
]);
Route::delete('/announcements/{announcementId}', [RetireAnnouncement::class, '__invoke'])->middleware([
    ...$write,
    RequireIfMatch::of('announcementId'),
]);
