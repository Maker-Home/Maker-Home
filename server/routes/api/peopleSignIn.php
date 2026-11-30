<?php

/*
 * The operations of the signIn tag on a person's record that the sign-in pages answer (docs/design.md
 * MEM-21, D119, SEC-14): an admin changing another person's sign-in address after checking a photo
 * ID. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\SignIn\ChangeSignInAddressForPerson;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::post('/people/{personId}/changeSignInAddress', [ChangeSignInAddressForPerson::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []), AlsoAsks::using('system.globalAdmin'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RoleHolder, RefusalCode::OwnRecord, RefusalCode::Unavailable),
    KeepIdempotency::class,
    AnswerStatus::using(202),
    // It changes nothing of the person until the new address is confirmed: it makes an ID check and a request to confirm.
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
