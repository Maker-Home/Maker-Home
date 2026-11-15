<?php

/*
 * The operations of the directory tag (docs/design.md MEM-13, DIR-1 to DIR-4): the fields the
 * organization defines, which anyone may read and an admin who manages them makes, changes and retires;
 * a person's values of them and their photo; a person's own choices for the member directory; and the
 * directory itself, searched and read by members in good standing or grace. Loaded under /api/v1 in the
 * api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Directory\ChangeDirectoryListing;
use App\Http\Controllers\Api\Directory\ChangeProfileField;
use App\Http\Controllers\Api\Directory\CreateProfileField;
use App\Http\Controllers\Api\Directory\ListProfileFields;
use App\Http\Controllers\Api\Directory\PutPersonPhoto;
use App\Http\Controllers\Api\Directory\ReadDirectoryEntry;
use App\Http\Controllers\Api\Directory\ReadDirectoryListing;
use App\Http\Controllers\Api\Directory\ReadDirectoryPhoto;
use App\Http\Controllers\Api\Directory\ReadPersonPhoto;
use App\Http\Controllers\Api\Directory\ReadPersonProfileFields;
use App\Http\Controllers\Api\Directory\RemovePersonPhoto;
use App\Http\Controllers\Api\Directory\RetireProfileField;
use App\Http\Controllers\Api\Directory\SearchDirectory;
use App\Http\Controllers\Api\Directory\SetPersonProfileFields;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\CountTarget;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Support\Directory\DirectorySettings;
use Illuminate\Support\Facades\Route;

$manage = [
    CheckPermission::using(Permission::MembersProfileFieldManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
];
$personal = [TokenScope::Everything, TokenScope::PersonalToken];
// The directory: a member in good standing or grace, with a token that carries their roles (DIR-2).
$directory = [
    CheckPermission::using(Permission::MembersDirectorySearch),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/profileFields', [ListProfileFields::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::none(),
]);
Route::post('/profileFields', [CreateProfileField::class, '__invoke'])->middleware([
    ...$manage,
    KeepIdempotency::class,
    // A record made by an admin's hand is made once, however often the call is sent.
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
]);
Route::patch('/profileFields/{profileFieldKey}', [ChangeProfileField::class, '__invoke'])->middleware($manage);
Route::delete('/profileFields/{profileFieldKey}', [RetireProfileField::class, '__invoke'])->middleware($manage);

Route::get('/people/{personId}/profileFields', [ReadPersonProfileFields::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersPersonView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(...$personal),
]);
Route::put('/people/{personId}/profileFields', [SetPersonProfileFields::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersPersonUpdate),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(...$personal),
]);

Route::put('/people/{personId}/photo', [PutPersonPhoto::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersPersonUpdate),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::Unavailable),
]);
// A person whose name the caller may not see is answered not found, as an id that names nobody (R129).
Route::delete('/people/{personId}/photo', [RemovePersonPhoto::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersPersonUpdate),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/people/{personId}/photo', [ReadPersonPhoto::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersPersonView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);

Route::get('/people/{personId}/directoryListing', [ReadDirectoryListing::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersDirectoryOwn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(...$personal),
]);
Route::put('/people/{personId}/directoryListing', [ChangeDirectoryListing::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersDirectoryOwn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(...$personal),
]);

// Each search is counted against the person searching too, by a setting of its own, so one member cannot
// harvest the directory (DIR-2); each read of an entry or a photo is counted against them by the class's.
Route::get('/directoryListings', [SearchDirectory::class, '__invoke'])->middleware([...$directory, CountTarget::caller(DirectorySettings::SEARCHES_PER_MINUTE)]);
Route::get('/directoryListings/{personId}', [ReadDirectoryEntry::class, '__invoke'])->middleware([...$directory, CountTarget::caller()]);
Route::get('/directoryListings/{personId}/photo', [ReadDirectoryPhoto::class, '__invoke'])->middleware([...$directory, CountTarget::caller(), DeclareRefusals::using(RefusalCode::Unavailable)]);
