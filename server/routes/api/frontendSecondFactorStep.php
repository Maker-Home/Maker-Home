<?php

/*
 * The operations of the frontendSecondFactorStep tag (docs/design.md SEC-2, API-13, D199): the step after
 * the first factor, of a sign-in or of a set-up or reset link, as a first-party frontend passes it on. Its
 * name makes every operation in it first-party only. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\FrontendSecondFactorStep\AnswerSecondFactorStep;
use App\Http\Controllers\Api\FrontendSecondFactorStep\BeginSecondFactorStep;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepsOwnTransactions;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::post('/frontendSignIns/secondFactorSteps', [BeginSecondFactorStep::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignInStep),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::SignInRanOut),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
Route::post('/frontendSignIns/secondFactorAnswers', [AnswerSecondFactorStep::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::SignInRanOut, RefusalCode::ChallengeNeeded, RefusalCode::Unavailable),
    KeepsOwnTransactions::class,
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
