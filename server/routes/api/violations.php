<?php

/*
 * The operations of the violations tag (docs/design.md VIO-1 to VIO-12): the violation types the organization
 * keeps, made, changed and retired; the violations recorded on people, listed, read, changed, withdrawn and
 * reviewed, with their files; and a person's own told violations, which the person and a guardian read.
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Violations\AddViolationFile;
use App\Http\Controllers\Api\Violations\ChangeViolation;
use App\Http\Controllers\Api\Violations\ChangeViolationType;
use App\Http\Controllers\Api\Violations\CreateViolationType;
use App\Http\Controllers\Api\Violations\ListPersonViolations;
use App\Http\Controllers\Api\Violations\ListViolations;
use App\Http\Controllers\Api\Violations\ListViolationTypes;
use App\Http\Controllers\Api\Violations\ReadViolation;
use App\Http\Controllers\Api\Violations\ReadViolationFile;
use App\Http\Controllers\Api\Violations\ReadViolationNeighbors;
use App\Http\Controllers\Api\Violations\ReadViolationType;
use App\Http\Controllers\Api\Violations\RecordViolation;
use App\Http\Controllers\Api\Violations\RemoveViolationFile;
use App\Http\Controllers\Api\Violations\RetireViolationType;
use App\Http\Controllers\Api\Violations\ReviewViolation;
use App\Http\Controllers\Api\Violations\WithdrawViolation;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

$admin = [
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/violationTypes', [ListViolationTypes::class, '__invoke'])->middleware([CheckPermission::byPath(), ...$admin]);
Route::post('/violationTypes', [CreateViolationType::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    ...$admin,
    DeclareRefusals::using(RefusalCode::NameTaken),
    KeepIdempotency::class,
    // A type made by an admin's hand is made once, however often the call is sent (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/violationTypes/{violationTypeId}', [ReadViolationType::class, '__invoke'])->middleware([CheckPermission::byPath(), ...$admin]);
Route::patch('/violationTypes/{violationTypeId}', [ChangeViolationType::class, '__invoke'])->middleware([CheckPermission::byPath(), ...$admin, DeclareRefusals::using(RefusalCode::NameTaken), RequireIfMatch::of('violationTypeId')]);
// Retiring is the type's delete: a retired type is kept for the violations that name it.
Route::delete('/violationTypes/{violationTypeId}', [RetireViolationType::class, '__invoke'])->middleware([CheckPermission::byPath(), ...$admin, DeclareRefusals::using(RefusalCode::AlreadyRetired), RequireIfMatch::of('violationTypeId')]);

// A holding limited to an area reaches the violations whose place is under it, which the operation's own code asks (VIO-9, PRM-5).
Route::get('/violations', [ListViolations::class, '__invoke'])->middleware([CheckPermission::byPath(eachRecord: true), ...$admin]);
Route::get('/violations/{violationId}', [ReadViolation::class, '__invoke'])->middleware([CheckPermission::byPath(), ...$admin]);
// A violation's place in the list, read as the list is: the violation the path names is refused as reading it is (ADM-1, R129).
Route::get('/violations/{violationId}/neighbors', [ReadViolationNeighbors::class, '__invoke'])->middleware([CheckPermission::byPath(resource: 'violation'), ...$admin]);
Route::patch('/violations/{violationId}', [ChangeViolation::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    ...$admin,
    DeclareRefusals::using(RefusalCode::OwnRecord, RefusalCode::ViolationWithdrawn, RefusalCode::UnknownReference),
    RequireIfMatch::of('violationId'),
]);
// A repeat with the same key answers the first withdrawal, and tells the person nothing twice.
Route::post('/violations/{violationId}/withdraw', [WithdrawViolation::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    ...$admin,
    DeclareRefusals::using(RefusalCode::OwnRecord, RefusalCode::ViolationWithdrawn),
    KeepIdempotency::class,
    RequireIfMatch::of('violationId'),
]);
Route::post('/violations/{violationId}/review', [ReviewViolation::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    ...$admin,
    DeclareRefusals::using(RefusalCode::OwnRecord, RefusalCode::ViolationWithdrawn, RefusalCode::AlreadyReviewed, RefusalCode::ViolationNotCounting),
    RequireIfMatch::of('violationId'),
]);
// A violation's files: added and removed with its edit, read with its view (PRM-1).
Route::post('/violations/{violationId}/files', [AddViolationFile::class, '__invoke'])->middleware([
    CheckPermission::partOf('violation'),
    ...$admin,
    DeclareRefusals::using(RefusalCode::OwnRecord, RefusalCode::FileRefused, RefusalCode::ViolationFileLimitReached, RefusalCode::ViolationWithdrawn, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A file sent twice by an admin's hand is added once (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/violations/{violationId}/files/{violationFileId}', [ReadViolationFile::class, '__invoke'])->middleware([
    CheckPermission::partOf('violation'),
    ...$admin,
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
Route::delete('/violations/{violationId}/files/{violationFileId}', [RemoveViolationFile::class, '__invoke'])->middleware([
    CheckPermission::partOf('violation'),
    ...$admin,
    DeclareRefusals::using(RefusalCode::OwnRecord, RefusalCode::ViolationWithdrawn),
    // A file taken from the violation's set of files is a row taken from a set, which takes no tag (API-26).
    RequireIfMatch::none(NoIfMatch::SetMember),
]);

// The person and a guardian of a child read the person's own told violations (the mine key, built in); an admin reads
// every one, and a steward limited to an area those under it, which the operation's own code asks (VIO-7, VIO-9).
Route::get('/people/{personId}/violations', [ListPersonViolations::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Guardian, Relationship::Own], eachRecord: true), AlsoAsks::using('members.violation.mine.view'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Nobody records one on themselves. A repeat with the same key answers the violation it first recorded.
Route::post('/people/{personId}/violations', [RecordViolation::class, '__invoke'])->middleware([
    CheckPermission::byPath(eachRecord: true),
    ...$admin,
    DeclareRefusals::using(RefusalCode::OwnRecord, RefusalCode::UnknownReference),
    KeepIdempotency::class,
    // A violation recorded by an admin's hand is recorded once, however often the call is sent (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
