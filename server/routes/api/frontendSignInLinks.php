<?php

/*
 * The operations of the frontendSignInLinks tag (docs/design.md API-13, SEC-14, SEC-16, SEC-20, SEC-32,
 * MEM-21, R96, R141): every link of the sign-in pages lands on a first-party frontend, and these are its
 * steps. A frontend asks for a sign-in or reset link for an address typed, opens a link that landed on
 * it, presses a sign-in link, sets a new password from a set-up or reset link, and presses a link that
 * confirms a new sign-in address, undoes a change of it or confirms an address for messages, each for
 * the browser whose handle it states. Loaded under /api/v1 in the api group and, the file's name
 * beginning `frontend`, behind the first-party step. Each takes the key alone.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\FrontendSignInLinks\ConfirmMessageAddressFromLink;
use App\Http\Controllers\Api\FrontendSignInLinks\ConfirmSignInAddressFromLink;
use App\Http\Controllers\Api\FrontendSignInLinks\OpenSignInLink;
use App\Http\Controllers\Api\FrontendSignInLinks\PressSignInLink;
use App\Http\Controllers\Api\FrontendSignInLinks\RequestSignInLink;
use App\Http\Controllers\Api\FrontendSignInLinks\SetPasswordFromLink;
use App\Http\Controllers\Api\FrontendSignInLinks\UndoSignInAddressFromLink;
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

Route::post('/frontendSignIns/linkRequests', [RequestSignInLink::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing, RefusalCode::ChallengeNeeded, RefusalCode::Unavailable),
    SetResponseStatus::using(202),
    KeepsOwnTransactions::class,
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::post('/frontendSignIns/openedLinks', [OpenSignInLink::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignInStep),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing, RefusalCode::LinkNotWorking),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::post('/frontendSignIns/linkPresses', [PressSignInLink::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing, RefusalCode::LinkNotWorking, RefusalCode::AnotherLinkOpened),
    KeepsOwnTransactions::class,
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
Route::post('/frontendSignIns/newPasswords', [SetPasswordFromLink::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing, RefusalCode::LinkNotWorking, RefusalCode::AnotherLinkOpened, RefusalCode::ChallengeNeeded, RefusalCode::Unavailable),
    KeepsOwnTransactions::class,
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
Route::post('/frontendSignIns/signInAddressConfirmations', [ConfirmSignInAddressFromLink::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing, RefusalCode::LinkNotWorking, RefusalCode::AnotherLinkOpened),
    SetResponseStatus::using(204),
    KeepsOwnTransactions::class,
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
Route::post('/frontendSignIns/signInAddressUndos', [UndoSignInAddressFromLink::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing, RefusalCode::LinkNotWorking, RefusalCode::AnotherLinkOpened),
    SetResponseStatus::using(204),
    KeepsOwnTransactions::class,
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
Route::post('/frontendSignIns/messageAddressConfirmations', [ConfirmMessageAddressFromLink::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing, RefusalCode::LinkNotWorking, RefusalCode::AnotherLinkOpened),
    SetResponseStatus::using(204),
    KeepsOwnTransactions::class,
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
