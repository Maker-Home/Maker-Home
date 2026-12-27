<?php

/*
 * The operations of the programs tag (EVT-1, EVT-5, AGE-4, PRM-13, CERT-11, EVT-17): the programs, the
 * reusable definitions of classes, which the admins who schedule events read, make, change and retire,
 * with their defaults and their lines for the age bands, each program's list of instructors and the links
 * it lists of its own. A person signed in also reads the programs they can come to, a person on a
 * program's list of instructors changes its description and picture (EVT-11), and the roster types a
 * program chooses among are listed. Three are public: the list of programs, the read of a program and a
 * program's picture, which a visitor reads for the Classes page (POR-8).
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Programs\AddProgramInstructor;
use App\Http\Controllers\Api\Programs\ChangeProgram;
use App\Http\Controllers\Api\Programs\ChangeProgramInstructor;
use App\Http\Controllers\Api\Programs\ChangeProgramText;
use App\Http\Controllers\Api\Programs\CreateProgram;
use App\Http\Controllers\Api\Programs\ListProgramInstructors;
use App\Http\Controllers\Api\Programs\ListProgramPricingLevels;
use App\Http\Controllers\Api\Programs\ListPrograms;
use App\Http\Controllers\Api\Programs\ListRosterTypes;
use App\Http\Controllers\Api\Programs\ReadProgram;
use App\Http\Controllers\Api\Programs\ReadProgramNeighbors;
use App\Http\Controllers\Api\Programs\ReadProgramPicture;
use App\Http\Controllers\Api\Programs\RemoveProgramInstructor;
use App\Http\Controllers\Api\Programs\RemoveProgramPicture;
use App\Http\Controllers\Api\Programs\RetireProgram;
use App\Http\Controllers\Api\Programs\SetProgramLinks;
use App\Http\Controllers\Api\Programs\SetProgramPicture;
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

// Anyone reads the programs: a visitor every program not retired, a person the programs they can come to, and an
// admin who holds the permission every program (POR-8, EVT-17).
Route::get('/programs', [ListPrograms::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.program.view', 'events.program.edit', AlsoAsks::builtIn('events.program.mine.view', Relationship::Audience), 'events.demand.view', AlsoAsks::builtIn('events.demand.mine.view', Relationship::ProgramInstructor), 'events.programInstructor.view'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    // The filters on demand, and another person as the instructor, are taken only from an admin who reads every program's.
    DeclareRefusals::using(RefusalCode::PermissionMissing, RefusalCode::SecondFactorNeeded),
]);
Route::post('/programs', [CreateProgram::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::AgeBandUnknown, RefusalCode::UnknownReference, RefusalCode::CertificationInUse, RefusalCode::ProgramGrantsNothing, RefusalCode::NotAClass, RefusalCode::InvalidArgument),
    KeepIdempotency::class,
    // A program sent twice by a person's hand is made once (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// Anyone reads a program not retired, a visitor too, whatever its audience; a retired program is read by an admin
// who holds the permission for every program (POR-8, EVT-17).
Route::get('/programs/{programId}', [ReadProgram::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.program.view', 'events.program.edit'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
// A program's place in the list of programs, read as the list is: its search, filters and order, the filters on
// demand and another person as the instructor refused as the list refuses them (ADM-1).
Route::get('/programs/{programId}/neighbors', [ReadProgramNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'program', alsoFor: [Relationship::Audience]), AlsoAsks::using('events.demand.view', AlsoAsks::builtIn('events.demand.mine.view', Relationship::ProgramInstructor), 'events.programInstructor.view', 'events.program.mine.view', 'events.program.edit'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AudienceExcludes),
]);
// A program's pricing levels a page at a time: the read gives those in force, and a retired one is read here (EVT-43).
Route::get('/programs/{programId}/pricingLevels', [ListProgramPricingLevels::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'program', alsoFor: [Relationship::Audience]), AlsoAsks::using('events.program.edit'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AudienceExcludes),
]);
Route::patch('/programs/{programId}', [ChangeProgram::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::AgeBandUnknown, RefusalCode::UnknownReference, RefusalCode::SessionIncomplete, RefusalCode::ProgramHasRegistrations, RefusalCode::CertificationInUse, RefusalCode::ProgramGrantsNothing, RefusalCode::Unavailable, RefusalCode::NotAClass, RefusalCode::InvalidArgument),
    RequireIfMatch::of('programId'),
]);
Route::delete('/programs/{programId}', [RetireProgram::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('programId'),
]);
// The links a program lists of its own, set whole by whoever manages programs, and by no permission an instructor
// holds (EVT-11). Every session of it shows them, read through the program. Nothing is announced. A PUT, so no
// idempotency key: the same list sent twice leaves one.
Route::put('/programs/{programId}/links', [SetProgramLinks::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'program'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('programId'),
]);
// A program's description, and nothing else of it, by whoever manages programs and by a person on its list
// of instructors through the relationship alone while their second factor is live (EVT-11).
Route::patch('/programs/{programId}/text', [ChangeProgramText::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'programText', alsoFor: [Relationship::ProgramInstructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('programId'),
]);
// A program's one picture (EVT-1, EVT-38, SEC-17), which every class of it shows: set in place of the one it
// had, or removed, by whoever changes its text. A PUT, so no idempotency key: the same picture sent twice
// leaves one.
Route::put('/programs/{programId}/picture', [SetProgramPicture::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'programText', alsoFor: [Relationship::ProgramInstructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::Unavailable),
    RequireIfMatch::of('programId'),
]);
Route::delete('/programs/{programId}/picture', [RemoveProgramPicture::class, '__invoke'])->middleware([
    CheckPermission::partOf('programText', alsoFor: [Relationship::ProgramInstructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('programId'),
]);
// A program's picture, given to anyone while the program is not retired, a visitor too, since the list of programs
// shows a visitor every program by its name and its picture (POR-8); counted against the address as every public
// read of a file is.
Route::get('/programs/{programId}/pictures/{programPictureId}', [ReadProgramPicture::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.program.view', 'events.program.edit'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
// A program's instructors are the holders of its certification for teachers: adding one grants it, and
// taking one off revokes it, each asking in its own code what granting and revoking ask (CERT-11), declared
// beside: adding asks the grant, and defining the certification where the program names none yet. The
// list is read through a role alone, so a person who reads the program as one who can come to it is
// refused it as any permission is refused, and counted so.
Route::get('/programs/{programId}/instructors', [ListProgramInstructors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'programInstructor'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotAClass),
]);
Route::post('/programs/{programId}/instructors', [AddProgramInstructor::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'programInstructor'), AlsoAsks::using('certifications.certificationHolding.create', 'certifications.certification.create'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RequirementsNotMet, RefusalCode::RenewalMethodNotAllowed, RefusalCode::UnknownReference, RefusalCode::PermissionNotHeld, RefusalCode::OwnRecord, RefusalCode::Unavailable, RefusalCode::NotAClass),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::SetMember),
    SetResponseStatus::using(201),
]);
// An instructor marks themselves active or not active for a program they teach, while their second factor
// is live, and an admin who manages events marks anyone on the list (CERT-11): the relationship
// programInstructor reaches the program, and own the person, so an instructor reaches no one else's row.
Route::patch('/programs/{programId}/instructors/{personId}', [ChangeProgramInstructor::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'programInstructor', alsoForEach: ['programId' => Relationship::ProgramInstructor, 'personId' => Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotAClass),
    RequireIfMatch::of('programInstructor'),
]);
Route::delete('/programs/{programId}/instructors/{personId}', [RemoveProgramInstructor::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'programInstructor', addressesPerson: []), AlsoAsks::using('certifications.certificationHolding.revoke'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable, RefusalCode::NotAClass),
    SetResponseStatus::using(204),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
Route::get('/rosterTypes', [ListRosterTypes::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'program'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
