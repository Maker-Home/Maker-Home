<?php

/*
 * The operations of the blasts tag (docs/design.md MSG-4, MSG-5, MSG-7, D102, D206): an admin's message to
 * mailing lists, by email, by text and to shared places; its preview and its test; its one send, set now or
 * for a set time, moved or canceled; and what came of it. Sending asks the permission to send for every
 * list of the blast, which the step for records asks of the blast the path names, so a holding limited to
 * one list sends to that list alone. A blast that sends an announcement is read here, and changed, sent,
 * canceled and kept only through the announcement (MSG-12). Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Blasts\CancelBlastSend;
use App\Http\Controllers\Api\Blasts\ChangeBlast;
use App\Http\Controllers\Api\Blasts\CreateBlast;
use App\Http\Controllers\Api\Blasts\ListBlasts;
use App\Http\Controllers\Api\Blasts\PreviewBlast;
use App\Http\Controllers\Api\Blasts\ReadBlast;
use App\Http\Controllers\Api\Blasts\RemoveBlast;
use App\Http\Controllers\Api\Blasts\SendBlast;
use App\Http\Controllers\Api\Blasts\SendBlastTest;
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

$view = [
    CheckPermission::using(Permission::MessagesBlastView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];
$write = [
    CheckPermission::using(Permission::MessagesBlastWrite),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/blasts', [ListBlasts::class, '__invoke'])->middleware($view);
Route::post('/blasts', [CreateBlast::class, '__invoke'])->middleware([
    ...$write,
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A record made by an admin's hand is made once, however often the call is sent.
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/blasts/{blastId}', [ReadBlast::class, '__invoke'])->middleware($view);
Route::patch('/blasts/{blastId}', [ChangeBlast::class, '__invoke'])->middleware([
    ...$write,
    DeclareRefusals::using(RefusalCode::AlreadySent, RefusalCode::BlastOfAnnouncement, RefusalCode::UnknownReference),
    RequireIfMatch::of('blastId'),
]);
Route::delete('/blasts/{blastId}', [RemoveBlast::class, '__invoke'])->middleware([
    ...$write,
    DeclareRefusals::using(RefusalCode::AlreadySent, RefusalCode::BlastOfAnnouncement),
    RequireIfMatch::of('blastId'),
]);
Route::post('/blasts/{blastId}/previews', [PreviewBlast::class, '__invoke'])->middleware([...$write, RequireIfMatch::none(NoIfMatch::SafeToRepeat)]);
Route::post('/blasts/{blastId}/tests', [SendBlastTest::class, '__invoke'])->middleware([
    ...$write,
    KeepIdempotency::class,
    DeclareRefusals::using(RefusalCode::NoWorkingChannel, RefusalCode::Unavailable, RefusalCode::UnknownReference),
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::put('/blasts/{blastId}/send', [SendBlast::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesBlastSend),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AlreadySent, RefusalCode::BlastOfAnnouncement, RefusalCode::InChargeElsewhere, RefusalCode::NoWorkingChannel, RefusalCode::SettingsNeeded, RefusalCode::Unavailable),
    AnswerStatus::using(202),
    RequireIfMatch::of('blastId'),
]);
Route::delete('/blasts/{blastId}/send', [CancelBlastSend::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesBlastSend),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AlreadySent, RefusalCode::BlastOfAnnouncement),
    RequireIfMatch::of('blastId'),
]);
