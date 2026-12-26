<?php

/*
 * The operations of the guardians tag (AGE-8): a guardian added to a person under 18 and taken off again.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Guardians\AddGuardian;
use App\Http\Controllers\Api\Guardians\RemoveGuardian;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

// An operation about the person its path names that answers no record of them (SEC-10).
$naming = static fn (string $permission, Reauthentication $reauthentication = Reauthentication::None): array => [
    $permission,
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using($reauthentication),
    CheckScope::using(TokenScope::Everything),
];

Route::post('/people/{personId}/guardians', [AddGuardian::class, '__invoke'])->middleware([
    ...$naming(CheckPermission::byPath(addressesPerson: [])),
    DeclareRefusals::using(RefusalCode::SameRecord, RefusalCode::GuardianNotAdult, RefusalCode::NotUnder18),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::SetMember),
    SetResponseStatus::using(201),
]);
Route::delete('/people/{personId}/guardians/{guardianPersonId}', [RemoveGuardian::class, '__invoke'])->middleware([...$naming(CheckPermission::byPath(addressesPerson: [])), RequireIfMatch::none(NoIfMatch::SetMember)]);
