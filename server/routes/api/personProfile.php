<?php

/*
 * The operations of profile fields, photos and the website directory (docs/design.md MEM-13, DIR-1 to DIR-4): the fields the
 * organization defines, which anyone may read and step through and an admin who manages them makes, changes and retires;
 * a person's values of them, the photo they give and the private one the organization takes in person; a person's own choices for the website directory; and the
 * website directory itself, searched and read by members in good standing or grace. Loaded under /api/v1 in the
 * api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
// use App\Enums\Permissions\BuiltInHolder;
use App\Http\Controllers\Api\People\ChangeProfileField;
use App\Http\Controllers\Api\People\CreateProfileField;
use App\Http\Controllers\Api\People\ListProfileFields;
use App\Http\Controllers\Api\People\ReadPersonPhoto;
use App\Http\Controllers\Api\People\ReadPersonPrivatePhoto;
use App\Http\Controllers\Api\People\ReadProfileFieldNeighbors;
use App\Http\Controllers\Api\People\RemovePersonPhoto;
use App\Http\Controllers\Api\People\RetireProfileField;
use App\Http\Controllers\Api\People\SetPersonPhoto;
use App\Http\Controllers\Api\People\SetPersonPrivatePhoto;
use App\Http\Controllers\Api\People\SetPersonProfileFields;
// The website directory's, switched off with its routes below.
// use App\Http\Controllers\Api\WebsiteDirectory\ChangeWebsiteDirectoryListing;
// use App\Http\Controllers\Api\WebsiteDirectory\ReadWebsiteDirectoryEntry;
// use App\Http\Controllers\Api\WebsiteDirectory\ReadWebsiteDirectoryListing;
// use App\Http\Controllers\Api\WebsiteDirectory\ReadWebsiteDirectoryPhoto;
// use App\Http\Controllers\Api\WebsiteDirectory\SearchWebsiteDirectory;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
// use App\Http\Middleware\CountTarget;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
// use App\Support\WebsiteDirectory\WebsiteDirectorySettings;
use Illuminate\Support\Facades\Route;

$manage = [
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];
$personal = [TokenScope::Everything];
// The website directory: a member in good standing or grace, with a token that carries their roles (DIR-2). Switched off
// with its routes below.
// $websiteDirectory = [
//     CheckPermission::byPath(resource: 'websiteDirectory', onlyFor: [BuiltInHolder::GoodStanding]),
//     RateLimit::using(RateLimitClass::SignedInMember),
//     CheckReauthentication::using(Reauthentication::None),
//     CheckScope::using(TokenScope::Everything),
// ];

Route::get('/profileFields', [ListProfileFields::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('members.profileField.edit'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::post('/profileFields', [CreateProfileField::class, '__invoke'])->middleware([
    ...$manage,
    KeepIdempotency::class,
    // A record made by an admin's hand is made once, however often the call is sent.
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A field's place in the list of fields, read as the list is, by anyone, under its one sight: a field of the
// admins' class is answered to anyone the list does not give it to as a key that names no field (ADM-1).
Route::get('/profileFields/{profileFieldKey}/neighbors', [ReadProfileFieldNeighbors::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('members.profileField.edit'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::patch('/profileFields/{profileFieldKey}', [ChangeProfileField::class, '__invoke'])->middleware([...$manage, RequireIfMatch::of('profileFieldKey')]);
Route::delete('/profileFields/{profileFieldKey}', [RetireProfileField::class, '__invoke'])->middleware([...$manage, RequireIfMatch::of('profileFieldKey')]);

Route::put('/people/{personId}/profileFields', [SetPersonProfileFields::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'person', alsoFor: [Relationship::Guardian, Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(...$personal),
    RequireIfMatch::of('personId'),
]);

Route::put('/people/{personId}/photo', [SetPersonPhoto::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'person', alsoFor: [Relationship::Guardian, Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::Unavailable),
    RequireIfMatch::of('personId'),
]);
// A person the caller does not reach by the view of people or a relationship is answered not found, as an id that names nobody (R129).
Route::delete('/people/{personId}/photo', [RemovePersonPhoto::class, '__invoke'])->middleware([
    CheckPermission::partOf('person', alsoFor: [Relationship::Guardian, Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('personId'),
]);
Route::get('/people/{personId}/photo', [ReadPersonPhoto::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'personPhoto', alsoFor: [Relationship::Guardian, Relationship::Own, Relationship::Student], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);

// Taken in person by the organization: by a role that gives it, or by an instructor whose student the person is through a
// program that lists it (members.programField.edit within that program), and never by the person themselves; nothing removes it.
// Its answer is the person's record, given only to a caller signed in or an integration key.
Route::put('/people/{personId}/privatePhoto', [SetPersonPrivatePhoto::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::OwnRecord, RefusalCode::FileRefused, RefusalCode::Unavailable),
    RequireIfMatch::of('personId'),
]);
// The person's own, their instructor's, or an admin's who views people: of the people who read a person, the person
// and the student's instructor alone; a guardian and the household are refused as for a person the caller may not see (R129).
Route::get('/people/{personId}/privatePhoto', [ReadPersonPrivatePhoto::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'person', alsoFor: [Relationship::Own, Relationship::Student], addressesPerson: [], fewerFor: true),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);

// The website directory (DIR-1 to DIR-5) is switched off until its form is decided again: its five operations are not
// offered, while its code, its tables and people's stored choices stay. Taking away the comment marks here, on its imports
// above and on $websiteDirectory switches it back on.
// Route::get('/people/{personId}/websiteDirectoryListing', [ReadWebsiteDirectoryListing::class, '__invoke'])->middleware([
//     CheckPermission::byPath(onlyFor: [Relationship::Own]),
//     RateLimit::using(RateLimitClass::SignedInMember),
//     CheckReauthentication::using(Reauthentication::None),
//     CheckScope::using(...$personal),
// ]);
// Route::put('/people/{personId}/websiteDirectoryListing', [ChangeWebsiteDirectoryListing::class, '__invoke'])->middleware([
//     CheckPermission::byPath(onlyFor: [Relationship::Own]),
//     RateLimit::using(RateLimitClass::SignedInMember),
//     CheckReauthentication::using(Reauthentication::None),
//     CheckScope::using(...$personal),
//     RequireIfMatch::of('websiteDirectoryListing'),
// ]);

// Each search is counted against the person searching too, by a setting of its own, so one member cannot
// harvest the website directory (DIR-2); each read of an entry or a photo is counted against them by the class's.
// Route::get('/websiteDirectoryListings', [SearchWebsiteDirectory::class, '__invoke'])->middleware([...$websiteDirectory, CountTarget::caller(WebsiteDirectorySettings::SEARCHES_PER_MINUTE)]);
// Route::get('/websiteDirectoryListings/{personId}', [ReadWebsiteDirectoryEntry::class, '__invoke'])->middleware([...$websiteDirectory, CountTarget::caller()]);
// Route::get('/websiteDirectoryListings/{personId}/photo', [ReadWebsiteDirectoryPhoto::class, '__invoke'])->middleware([...$websiteDirectory, CountTarget::caller(), DeclareRefusals::using(RefusalCode::Unavailable)]);
