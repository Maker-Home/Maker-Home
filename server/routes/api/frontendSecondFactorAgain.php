<?php

/*
 * The operations of the frontendSecondFactorAgain tag (docs/design.md SEC-21, SEC-2, API-13): the second
 * factor given again on a first-party frontend, which brings a role's powers back. Loaded under /api/v1
 * in the api group and, its name beginning `frontend`, behind the first-party step. Each takes the
 * person's token beside the frontend's marked key, and acts on the sign-in session that token names.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\FrontendSecondFactorAgain\BeginSecondFactorAgain;
use App\Http\Controllers\Api\FrontendSecondFactorAgain\GiveSecondFactorAgain;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepsOwnTransactions;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// The browser's own sign-in session, which the token names, so the path names no record.
$own = [
    CheckPermission::byPath(resource: 'signIn', onlyFor: [Relationship::Own], ownRecords: true),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::post('/frontendReauthentications/secondFactorAgainSteps', [BeginSecondFactorAgain::class, '__invoke'])->middleware([
    ...$own, AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    DeclareRefusals::using(RefusalCode::NoSecondFactor),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
// A guess is counted before it is checked, and the count stands when the answer is refused.
Route::post('/frontendReauthentications/secondFactorAgainAnswers', [GiveSecondFactorAgain::class, '__invoke'])->middleware([
    ...$own, AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    DeclareRefusals::using(RefusalCode::NotFound),
    KeepsOwnTransactions::class,
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
