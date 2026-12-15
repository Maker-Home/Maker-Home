<?php

/*
 * The operations of the frontendSignIn tag (docs/design.md API-13, API-14, SEC-21, SEC-70): a browser signed in
 * with a password, or with a passkey alone and its challenge, on a first-party frontend's own pages, the one-time code a signed-in browser is given,
 * and signing it out, and the challenge a public step of signing in draws. Loaded under /api/v1 in the api group and, its name beginning `frontend`, behind the
 * first-party step. Each takes the frontend's key alone.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\FrontendSignIn\BeginPasskeySignIn;
use App\Http\Controllers\Api\FrontendSignIn\IssueSignInCode;
use App\Http\Controllers\Api\FrontendSignIn\ReadSignInChallenge;
use App\Http\Controllers\Api\FrontendSignIn\SignInWithPasskey;
use App\Http\Controllers\Api\FrontendSignIn\SignInWithPassword;
use App\Http\Controllers\Api\FrontendSignIn\SignOutFrontendBrowser;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepsOwnTransactions;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::post('/frontendSignIns/passwords', [SignInWithPassword::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::SignInRefused, RefusalCode::PasswordTooShort, RefusalCode::ChallengeNeeded, RefusalCode::Unavailable),
    KeepsOwnTransactions::class,
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
Route::get('/frontendSignIns/challenge', [ReadSignInChallenge::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignInStep),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
Route::post('/frontendSignIns/passkeyChallenges', [BeginPasskeySignIn::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignInStep),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
Route::post('/frontendSignIns/passkeys', [SignInWithPasskey::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::SignInRefused),
    KeepsOwnTransactions::class,
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
Route::post('/frontendSignIns/codes', [IssueSignInCode::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignInStep),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::SignInNeeded, RefusalCode::RedirectUriRefused),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::post('/frontendSignIns/signOuts', [SignOutFrontendBrowser::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
