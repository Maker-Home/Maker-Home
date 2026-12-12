<?php

/*
 * The operations of the frontendReauthentication tag (docs/design.md SEC-59, API-13, D200): a reauthentication begun,
 * given, sent as a link, its link opened and pressed, in one dialog on a first-party frontend, by the
 * browser signed in to the session the person's token names. Loaded under /api/v1 in the api group and,
 * by its name, behind the first-party step. Those that check a secret keep their own transactions, so a
 * guess counted stays counted when the call is refused; so does sending a link, which is sent outside
 * any transaction.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\FrontendReauthentication\AnswerReauthentication;
use App\Http\Controllers\Api\FrontendReauthentication\AnswerReauthenticationByLink;
use App\Http\Controllers\Api\FrontendReauthentication\BeginReauthentication;
use App\Http\Controllers\Api\FrontendReauthentication\OpenReauthenticationLink;
use App\Http\Controllers\Api\FrontendReauthentication\SendReauthenticationLink;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepsOwnTransactions;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

// Each acts on a reauthentication of the caller's own sign-in session: one asked by the call, or one its path names.
$own = static fn (string $permission): array => [
    $permission,
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::post('/frontendReauthentications', [BeginReauthentication::class, '__invoke'])->middleware([
    ...$own(CheckPermission::byPath(resource: 'signIn', onlyFor: [Relationship::Own], ownRecords: true)), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    DeclareRefusals::using(RefusalCode::NoReauthenticationAsked),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
Route::post('/frontendReauthentications/openedLinks', [OpenReauthenticationLink::class, '__invoke'])->middleware([
    ...$own(CheckPermission::byPath(resource: 'signIn', onlyFor: [Relationship::Own], ownRecords: true)), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    DeclareRefusals::using(RefusalCode::LinkNotWorking),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::post('/frontendReauthentications/linkPresses', [AnswerReauthenticationByLink::class, '__invoke'])->middleware([
    ...$own(CheckPermission::byPath(resource: 'signIn', onlyFor: [Relationship::Own], ownRecords: true)), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    DeclareRefusals::using(RefusalCode::LinkNotWorking),
    KeepsOwnTransactions::class,
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
Route::post('/frontendReauthentications/{reauthenticationId}/answers', [AnswerReauthentication::class, '__invoke'])->middleware([
    ...$own(CheckPermission::byPath(resource: 'signIn', onlyFor: [Relationship::Own])), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    DeclareRefusals::using(RefusalCode::PasswordTooShort),
    KeepsOwnTransactions::class,
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
Route::post('/frontendReauthentications/{reauthenticationId}/links', [SendReauthenticationLink::class, '__invoke'])->middleware([
    ...$own(CheckPermission::byPath(resource: 'signIn', onlyFor: [Relationship::Own])), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    DeclareRefusals::using(RefusalCode::LinkNotWorking),
    KeepsOwnTransactions::class,
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
