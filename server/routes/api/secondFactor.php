<?php

/*
 * The second factor part's operation of the signIn tag (docs/design.md SEC-61, D118): a system admin
 * resetting another person's lost second factor. Loaded under /api/v1 in the api group. Setting a factor
 * up, removing one and proving one are done on the sign-in pages, which are not operations (API-13).
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\SignIn\ResetSecondFactor;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::post('/people/{personId}/secondFactorResets', [ResetSecondFactor::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersSecondFactorReset),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::OwnSecondFactor, RefusalCode::NoSecondFactor),
    AnswerStatus::using(204),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
