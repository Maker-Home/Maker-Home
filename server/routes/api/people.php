<?php

/*
 * The operations of the people tag (docs/design.md MEM-1, MEM-2, MEM-10, MEM-13, MEM-14, AGE-8, PRM-15,
 * SEC-10, API-5): the roll, one person's record, corrections under a role, likely duplicates and merges,
 * suspension and the household; a person brought up to date from the old member system and how
 * that went (MIG-6), what a person still needs before a certification is granted to them (CERT-15), and the
 * link that confirms the address a person's messages go to (MEM-21), and the messages an admin writes to a
 * person from their page (ADM-2), and an admin's note on a person (ADM-2), each of which reads a person. Loaded
 * under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\People\ChangePerson;
use App\Http\Controllers\Api\People\ChangePersonDateOfBirth;
use App\Http\Controllers\Api\People\CreatePerson;
use App\Http\Controllers\Api\People\IdentifyPerson;
use App\Http\Controllers\Api\People\ListPeople;
use App\Http\Controllers\Api\People\ListPersonRequirements;
use App\Http\Controllers\Api\People\ListPossibleDuplicates;
use App\Http\Controllers\Api\People\MergePeople;
use App\Http\Controllers\Api\People\MergePeopleWithSignIn;
use App\Http\Controllers\Api\People\ReadPerson;
use App\Http\Controllers\Api\People\ReadPersonImportRefresh;
use App\Http\Controllers\Api\People\ReadPersonNeighbors;
use App\Http\Controllers\Api\People\ReadPersonNote;
use App\Http\Controllers\Api\People\RefreshPersonFromImport;
use App\Http\Controllers\Api\People\ReinstatePerson;
use App\Http\Controllers\Api\People\SendAdminMessage;
use App\Http\Controllers\Api\People\SendEmailConfirmationLink;
use App\Http\Controllers\Api\People\SetPersonLegalName;
use App\Http\Controllers\Api\People\SetPersonNote;
use App\Http\Controllers\Api\People\SetPersonProgramFields;
use App\Http\Controllers\Api\People\SuspendPerson;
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

$admin = static fn (string $permission, Reauthentication $reauthentication = Reauthentication::None): array => [
    $permission,
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using($reauthentication),
    CheckScope::using(TokenScope::Everything),
];
$member = static fn (string $permission): array => [
    $permission,
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

// A caller who lists every person reads the roll; an instructor, through the relationship student, their students alone.
// The roll is read by one who also holds the permission to view people: its code asks members.person.view, and a caller without
// it is answered as an instructor is, their students alone, or refused naming it.
Route::get('/people', [ListPeople::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'personList', alsoFor: [Relationship::Student], ownRecords: true), AlsoAsks::using('members.person.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A caller who may make a person and not see names is answered not found, and nothing is kept (R129).
Route::post('/people', [CreatePerson::class, '__invoke'])->middleware([...$admin(CheckPermission::byPath()), AlsoAsks::using('members.dateOfBirth.edit', 'members.personNote.edit'),
    DeclareRefusals::using(RefusalCode::NotFound, RefusalCode::DateOfBirthOnRecord), KeepIdempotency::class, SetResponseStatus::using(201), RequireIfMatch::none(NoIfMatch::MakesRecord)]);
// Whose badge a scanned code is, answered as a row of the list of people; the code is used once, and a code
// refused is a failure of the check-in class (SEC-7). A person the caller may not see is answered not found (R129).
Route::post('/people/identify', [IdentifyPerson::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::CheckIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotFound, RefusalCode::CredentialNotAccepted),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
Route::get('/people/{personId}', [ReadPerson::class, '__invoke'])->middleware([...$member(CheckPermission::byPath(alsoFor: [Relationship::Guardian, Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer, Relationship::Student]))]);
Route::patch('/people/{personId}', [ChangePerson::class, '__invoke'])->middleware([
    ...$member(CheckPermission::byPath(alsoFor: [Relationship::Guardian, Relationship::Own])), AlsoAsks::using('members.dateOfBirth.edit', 'members.person.mine.edit', 'members.legalName.edit'),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::LegalNameLocked, RefusalCode::OwnRecord, RefusalCode::DateOfBirthOnRecord, RefusalCode::Unavailable),
    RequireIfMatch::of('personId'),
]);
Route::put('/people/{personId}/legalName', [SetPersonLegalName::class, '__invoke'])->middleware([
    ...$admin(CheckPermission::byPath()),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::OwnRecord),
    RequireIfMatch::of('personId'),
]);
// An admin's note on a person (ADM-2): its own permissions, given by a role alone, so no relationship reads it and
// the person is never given their own note.
Route::get('/people/{personId}/note', [ReadPersonNote::class, '__invoke'])->middleware([...$admin(CheckPermission::byPath(resource: 'personNote'))]);
Route::put('/people/{personId}/note', [SetPersonNote::class, '__invoke'])->middleware([
    ...$admin(CheckPermission::byPath(resource: 'personNote')),
    RequireIfMatch::of('personNote'),
]);
// A person gives their own date of birth once, where none is on record; nobody gives it for them (PRM-10).
Route::put('/people/{personId}/dateOfBirth', [ChangePersonDateOfBirth::class, '__invoke'])->middleware([
    ...$member(CheckPermission::byPath(alsoFor: [Relationship::Own])),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::OwnRecord, RefusalCode::AgeBandMismatch, RefusalCode::DateOfBirthConflict),
    RequireIfMatch::of('personId'),
]);
// A student's fields that their program lists, set by an instructor of it: the one decider of a program's fields reaches the
// person for any field (R129), and the operation asks it again for the program named and each field sent.
Route::patch('/people/{personId}/programFields', [SetPersonProgramFields::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere),
    RequireIfMatch::of('personId'),
]);
// A person the caller does not reach by the view of people or a relationship is answered not found, as an id that names nobody (R129).
// Only a caller who lists every person compares records, which the operation asks: an instructor's students are no list to compare.
Route::get('/people/{personId}/possibleDuplicates', [ListPossibleDuplicates::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'personList', addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A person's place in a list of people, read as the list is; a person the caller does not reach by the view of
// people or a relationship is answered not found, as an id that names nobody (R129).
Route::get('/people/{personId}/neighbors', [ReadPersonNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'personList', addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/people/{personId}/merge', [MergePeople::class, '__invoke'])->middleware([
    ...$admin(CheckPermission::byPath()),
    DeclareRefusals::using(RefusalCode::SameRecord, RefusalCode::SignInOnRecord, RefusalCode::UnknownReference, RefusalCode::HouseholdConflict, RefusalCode::OwnRecord, RefusalCode::RoleHolder, RefusalCode::DateOfBirthConflict, RefusalCode::LegalNameConflict, RefusalCode::BillingDayConflict, RefusalCode::AlreadyRegistered, RefusalCode::Unavailable),
    // A merge takes both people's ledger locks before the kept person's row, as the merge itself does.
    RequireIfMatch::of('personMerge'),
]);
Route::post('/people/{personId}/mergeWithSignIn', [MergePeopleWithSignIn::class, '__invoke'])->middleware([
    ...$admin(CheckPermission::byPath(), Reauthentication::Recent),
    DeclareRefusals::using(RefusalCode::SameRecord, RefusalCode::UnknownReference, RefusalCode::HouseholdConflict, RefusalCode::OwnRecord, RefusalCode::RoleHolder, RefusalCode::DateOfBirthConflict, RefusalCode::LegalNameConflict, RefusalCode::BillingDayConflict, RefusalCode::AlreadyRegistered, RefusalCode::Unavailable),
    // A merge takes both people's ledger locks before the kept person's row, as the merge itself does.
    RequireIfMatch::of('personMerge'),
]);
Route::post('/people/{personId}/suspend', [SuspendPerson::class, '__invoke'])->middleware([
    ...$admin(CheckPermission::byPath(), Reauthentication::Recent),
    DeclareRefusals::using(RefusalCode::AlreadySuspended, RefusalCode::Unavailable),
    RequireIfMatch::of('personId'),
]);
Route::post('/people/{personId}/reinstate', [ReinstatePerson::class, '__invoke'])->middleware([
    ...$admin(CheckPermission::byPath(), Reauthentication::Recent),
    DeclareRefusals::using(RefusalCode::Unavailable),
    RequireIfMatch::of('personId'),
]);
Route::post('/people/{personId}/importRefreshes', [RefreshPersonFromImport::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'importRefresh', addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RunInProgress, RefusalCode::Unavailable),
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::get('/people/{personId}/importRefreshes/{importRunId}', [ReadPersonImportRefresh::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'importRefresh', addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// What certifications require of a person, and whether they meet each (CERT-15, MEM-22), read in two ways and no
// other: naming the certifications, by whoever may grant each to the person; naming none, what the onboarding tool
// grants, by whoever may act on the person in one of its steps. No relationship gives the read. The person is asked
// only that the caller sees them in the list of people, an instructor their student among them, since an
// instructor acts on a student by the steps their program carries (PRM-15); the operation's own code asks the rest,
// each key it asks declared beside: the permission to grant, each step's, and those that show whether a
// requirement is met, the badge's by the list of people this route asks already. A narrowed personal token is admitted by the members' entries or by the admin work, which
// granting asks, so one of the certifications without the admin work is refused here, and each way asks its own
// of the token's choice.
Route::get('/people/{personId}/requirements', [ListPersonRequirements::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'personList', alsoFor: [Relationship::Student], addressesPerson: []),
    AlsoAsks::using('certifications.certificationHolding.create', 'members.identityCheck.create', 'members.privatePhoto.edit', 'members.programField.edit', 'access.accessCard.create', 'members.paperSignature.create'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::RolePowers),
    DeclareRefusals::using(RefusalCode::UnknownReference),
]);
Route::post('/people/{personId}/sendEmailConfirmationLink', [SendEmailConfirmationLink::class, '__invoke'])->middleware([
    CheckPermission::byPath(action: 'edit', alsoFor: [Relationship::Guardian, Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
// A message an admin writes to a person from their page (ADM-2, MSG-8), an admin's act: no relationship gives
// its permission. The message is read in the one list of messages, as every message is.
Route::post('/people/{personId}/adminMessages', [SendAdminMessage::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ChannelUnsupported),
    KeepIdempotency::class,
    // A repeat sent without a key would write the message, and tell the person, twice.
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
