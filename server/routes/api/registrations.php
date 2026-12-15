<?php

/*
 * The operations of the registrations tag (docs/design.md EVT-3, EVT-4, EVT-7, EVT-33, AGE-6, POR-8, ADM-1,
 * R524): registering for an event and canceling, sending a new session pass, the
 * holds of seats an admin sees and lets go, a person's own registrations, the press that proves a
 * registration's address, who is registered for an event, and taking a class's attendance: checking
 * people in, marking no-shows and who completed, and submitting it (EVT-9, EVT-10); and the walk-in
 * codes an instructor makes to let a person in at the door (EVT-40); and a person acknowledging the warning
 * for a missed class (EVT-21); an event's access records (EVT-37), a class's check-in tablets (HW-11), and
 * the requests for a signature that a tablet makes from a credential scanned at it (HW-12), which are a
 * class's check-in; and changing a registration's pricing level (EVT-44).
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Registrations\AcknowledgeNoShow;
use App\Http\Controllers\Api\Registrations\CancelRegistration;
use App\Http\Controllers\Api\Registrations\ChangeCheckIn;
use App\Http\Controllers\Api\Registrations\ChangeRegistrationPricingLevel;
use App\Http\Controllers\Api\Registrations\CheckInRegistration;
use App\Http\Controllers\Api\Registrations\ClearRegistrationCompletion;
use App\Http\Controllers\Api\Registrations\ClearRegistrationNoShow;
use App\Http\Controllers\Api\Registrations\ConfirmRegistrationAddress;
use App\Http\Controllers\Api\Registrations\CreateHardwareSignatureRequest;
use App\Http\Controllers\Api\Registrations\CreateSignatureRequest;
use App\Http\Controllers\Api\Registrations\CreateWalkInCode;
use App\Http\Controllers\Api\Registrations\ListPersonRegistrations;
use App\Http\Controllers\Api\Registrations\ListSessionAccessRecords;
use App\Http\Controllers\Api\Registrations\ListSessionCheckIns;
use App\Http\Controllers\Api\Registrations\ListSessionCheckInTablets;
use App\Http\Controllers\Api\Registrations\ListSessionRegistrations;
use App\Http\Controllers\Api\Registrations\ListSessionSignatureRequests;
use App\Http\Controllers\Api\Registrations\ListWalkInCodes;
use App\Http\Controllers\Api\Registrations\MarkRegistrationNoShow;
use App\Http\Controllers\Api\Registrations\PointCheckInTablet;
use App\Http\Controllers\Api\Registrations\ReadRegistration;
use App\Http\Controllers\Api\Registrations\ReadRegistrationPhoto;
use App\Http\Controllers\Api\Registrations\ReadSignatureRequest;
use App\Http\Controllers\Api\Registrations\ReadWalkInCode;
use App\Http\Controllers\Api\Registrations\RegisterForSession;
use App\Http\Controllers\Api\Registrations\RegisterPersonForSession;
use App\Http\Controllers\Api\Registrations\ReissueRegistrationPass;
use App\Http\Controllers\Api\Registrations\ReleaseCheckInTablet;
use App\Http\Controllers\Api\Registrations\RemoveCheckIn;
use App\Http\Controllers\Api\Registrations\SearchSessionRegistrations;
use App\Http\Controllers\Api\Registrations\SetRegistrationCompletion;
use App\Http\Controllers\Api\Registrations\SignSignatureRequestAgreement;
use App\Http\Controllers\Api\Registrations\SubmitSessionAttendance;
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

// A person the caller may not be given is answered not found, as an id that names nobody (R129).
Route::post('/people/{personId}/registrations', [RegisterForSession::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Guardian, Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer], addressesPerson: []), AlsoAsks::using('money.invoiceAdjustment.create', 'money.invoice.pay'),
    // Its callers are always signed in, so each is counted as the person, never by the address (SEC-7).
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    // notFound is the charger's, for a payer merged away while the charge was on its way.
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::RegistrationNotHere, RefusalCode::SessionCanceled, RefusalCode::SessionEnded, RefusalCode::RegistrationClosed, RefusalCode::RegistrationBlocked, RefusalCode::NotInGoodStanding, RefusalCode::AudienceExcludes, RefusalCode::AgeLineExcludes, RefusalCode::GuardianNeeded, RefusalCode::CertificationRequired, RefusalCode::GuestsNotAllowed, RefusalCode::AlreadyRegistered, RefusalCode::SessionFull, RefusalCode::PricingLevelSoldOut, RefusalCode::PaymentUnderWay, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::InChargeElsewhere, RefusalCode::NotFound, RefusalCode::WalkInCodeRefused, RefusalCode::PriceChanged, RefusalCode::CodeRefused, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would register, and charge for the seats, twice (PAY-16).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/people/{personId}/registrations', [ListPersonRegistrations::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Guardian, Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer, Relationship::Registrar, Relationship::ScopeSubject], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The link that manages one registration reaches it alone, read and canceled; the link that appeals a
// no-show reads that one registration and its no-show (SEC-32).
Route::get('/registrations/{registrationId}', [ReadRegistration::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Guardian, Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer, Relationship::Registrar, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::ManageRegistrationLink, TokenScope::NoShowAppealLink),
]);
Route::post('/registrations/{registrationId}/cancel', [CancelRegistration::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Guardian, Relationship::Own, Relationship::Registrar, Relationship::ScopeSubject]), AlsoAsks::using('events.registration.mine.cancel'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::ManageRegistrationLink),
    DeclareRefusals::using(RefusalCode::RegistrationClosed, RefusalCode::CancelsLinked, RefusalCode::PaymentUnderWay, RefusalCode::NotRefundableHere, RefusalCode::PluginNotOffered, RefusalCode::CurrencyRefused, RefusalCode::UnknownReference, RefusalCode::RefundTooLarge, RefusalCode::PartRefundNotOffered, RefusalCode::RefundOrderLapsed, RefusalCode::PaymentDisputed, RefusalCode::Unavailable),
    // A repeat answers what the first cancel gave back, and gives nothing back twice.
    KeepIdempotency::class,
    RequireIfMatch::of('registrationId'),
]);
// A change of the pricing level (EVT-44): by the person, their guardian or whoever registered and paid for them,
// until the time the event sets; by an admin who manages events, and an instructor of the class, until attendance
// is submitted. A repeat answers what the first change did, and gives nothing back or opens nothing twice.
Route::post('/registrations/{registrationId}/changePricingLevel', [ChangeRegistrationPricingLevel::class, '__invoke'])->middleware([
    // money.invoice.pay: asked of a caller who is not the payer and charges the payer's saved method (PAY-19).
    CheckPermission::byPath(alsoFor: [Relationship::Guardian, Relationship::Own, Relationship::Registrar, Relationship::Instructor]), AlsoAsks::using('money.invoice.pay'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    // notFound: a payer merged away meanwhile. The rest: what the refunds part and the purchases part refuse.
    DeclareRefusals::using(RefusalCode::RegistrationNotValid, RefusalCode::SessionCanceled, RefusalCode::PricingLevelChangeNotAllowed, RefusalCode::PricingLevelChangeClosed, RefusalCode::AttendanceSubmitted, RefusalCode::UnknownReference, RefusalCode::PricingLevelSoldOut, RefusalCode::PaymentUnderWay, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::OverLimit, RefusalCode::NotRefundableHere, RefusalCode::PluginNotOffered, RefusalCode::RefundTooLarge, RefusalCode::PartRefundNotOffered, RefusalCode::RefundOrderLapsed, RefusalCode::PaymentDisputed, RefusalCode::NotFound, RefusalCode::Unavailable, RefusalCode::PriceChanged, RefusalCode::NoSavedMethod, RefusalCode::InChargeElsewhere, RefusalCode::NothingOwed, RefusalCode::ReauthenticationNeeded),
    KeepIdempotency::class,
    // A repeat sent without a key would give back, open a purchase of the difference, or charge the saved method, twice (API-4).
    RequireIdempotencyKey::class,
    RequireIfMatch::of('registrationId'),
]);
// A new session pass in place of a lost one, sent to the address the confirmation went to and counted
// against the limit of mail to it (R57, R278). A repeat with the same key sends nothing more.
Route::post('/registrations/{registrationId}/reissuePass', [ReissueRegistrationPass::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Guardian, Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PassNotIssued, RefusalCode::OverLimit),
    KeepIdempotency::class,
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
// A registrant the caller may not see is left out of the list (R129). An instructor of the class reads it too.
Route::get('/sessions/{sessionId}/registrations', [ListSessionRegistrations::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'roster', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The roster's photo of a person confirmed: for an admin who reads the roster, and an instructor of the
// event through the relationship alone. A person the roster does not give the caller is answered not found
// before the query is read.
Route::get('/registrations/{registrationId}/photo', [ReadRegistrationPhoto::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'roster', alsoFor: [Relationship::Instructor]), AlsoAsks::using('members.person.view'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
Route::post('/sessions/{sessionId}/registrations', [RegisterPersonForSession::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    // A person the caller may not see is unknownReference, as one not on file (R129). A key alone is
    // unavailable while the update that keeps it as who registered has not run.
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::RegistrationNotHere, RefusalCode::SessionCanceled, RefusalCode::SessionEnded, RefusalCode::RegistrationClosed, RefusalCode::RegistrationBlocked, RefusalCode::NotInGoodStanding, RefusalCode::AudienceExcludes, RefusalCode::AgeLineExcludes, RefusalCode::GuardianNeeded, RefusalCode::GuestsNotAllowed, RefusalCode::AlreadyRegistered, RefusalCode::SessionFull, RefusalCode::PricingLevelSoldOut, RefusalCode::PaymentUnderWay, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NotFound, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would register the person twice, or leave two invoices (PAY-16).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// The person, or their guardian, acknowledges the warning for a missed class (EVT-21). A repeat changes nothing.
Route::post('/registrations/{registrationId}/acknowledgeNoShow', [AcknowledgeNoShow::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Guardian, Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotANoShow),
    RequireIfMatch::of('registrationId'),
]);
// The press on the page the link in a purchase's confirmation opens, with that link's token alone (SEC-32).
// That token reads no registration, so it is asked no tag; a second press answers the first and changes nothing.
Route::post('/registrations/{registrationId}/confirmAddress', [ConfirmRegistrationAddress::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::ConfirmRegistrationAddressLink),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
// Checking a person in, by an instructor of the class, an admin who checks people in to any class, or a
// check-in tablet pointed at the class (EVT-9, HW-11). A tap on a name or a scan of a code, counted in a
// class of its own (POR-12).
Route::post('/sessions/{sessionId}/checkIns', [CheckInRegistration::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::CheckIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::SessionCanceled, RefusalCode::AttendanceSubmitted, RefusalCode::TooEarly, RefusalCode::RegistrationNotValid, RefusalCode::AlreadyCheckedIn, RefusalCode::NotRegistered, RefusalCode::CredentialNotAccepted),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// Finding a person registered for a class by a typed name, at most five, for a tap that checks them in: a
// check-in tablet's way to a name without the roster (EVT-9, HW-11), counted in the check-in's class.
Route::get('/sessions/{sessionId}/registrationSearch', [SearchSessionRegistrations::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::CheckIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::EventsRead),
]);
Route::get('/sessions/{sessionId}/checkIns', [ListSessionCheckIns::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'roster', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A change of a check-in or a mark: a person the roster does not give the caller is answered not found
// before the body is read.
Route::patch('/checkIns/{checkInId}', [ChangeCheckIn::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AttendanceSubmitted),
    RequireIfMatch::of('checkInId'),
]);
Route::delete('/checkIns/{checkInId}', [RemoveCheckIn::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AttendanceSubmitted),
    RequireIfMatch::of('checkInId'),
]);
Route::put('/registrations/{registrationId}/noShow', [MarkRegistrationNoShow::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'attendance', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AttendanceSubmitted, RefusalCode::RegistrationNotValid, RefusalCode::AlreadyCheckedIn),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
Route::delete('/registrations/{registrationId}/noShow', [ClearRegistrationNoShow::class, '__invoke'])->middleware([
    CheckPermission::partOf('attendance', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AttendanceSubmitted, RefusalCode::RegistrationNotValid),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
// A mark of completion, and its clearing, take the tag of any shape of the registration the caller is given, the
// person's row of the roster among them, which an instructor of the class is given as an admin is, and answer that row.
Route::put('/registrations/{registrationId}/completion', [SetRegistrationCompletion::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'attendance', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::OwnRegistration, RefusalCode::AttendanceSubmitted, RefusalCode::RegistrationNotValid, RefusalCode::NotCheckedIn, RefusalCode::RequirementsNotMet, RefusalCode::Unavailable, RefusalCode::NotAClass),
    RequireIfMatch::of('registrationId'),
]);
Route::delete('/registrations/{registrationId}/completion', [ClearRegistrationCompletion::class, '__invoke'])->middleware([
    CheckPermission::partOf('attendance', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::OwnRegistration, RefusalCode::AttendanceSubmitted),
    RequireIfMatch::of('registrationId'),
]);
// A repeat is answered as it stands and changes nothing.
Route::post('/sessions/{sessionId}/submitAttendance', [SubmitSessionAttendance::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::SessionCanceled, RefusalCode::SessionNotStarted, RefusalCode::RequirementsNotMet, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIfMatch::of('sessionId'),
]);
// A walk-in code: an instructor of the event makes one, through the relationship alone while their
// second factor is live, counted a code made and never a refused call (EVT-40).
Route::post('/sessions/{sessionId}/walkInCodes', [CreateWalkInCode::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::WalkInCode),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::SessionCanceled, RefusalCode::RegistrationNotHere, RefusalCode::AttendanceSubmitted),
    // A press sent twice with one key makes one code, and the secret the first answer gave stands (API-4).
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// An event's codes, to its instructors and an admin who reads its roster.
Route::get('/sessions/{sessionId}/walkInCodes', [ListWalkInCodes::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'roster', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Anyone who holds a code reads it with its secret; a wrong secret is recorded as a refused credential, and
// its refusal is counted as a failure of the class.
Route::get('/walkInCodes/{walkInCodeId}', [ReadWalkInCode::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
// Show code to sign, or Email the link: a code or links for one person who waits on what the class asks to be
// signed, asking one document of it (CNT-7), made by an instructor of the class through the relationship, an admin who checks people in to any class, or a
// check-in tablet pointed at the class (AGR-6, HW-11). A person the roster does not give the caller is
// answered not found before the body is read. An address typed is counted by the operation, as for joining
// a waitlist (SEC-14).
Route::post('/checkIns/{checkInId}/signatureRequests', [CreateSignatureRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'checkInSignatureRequest', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::CheckIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    // registrationNotValid: the registration is not confirmed. overLimit: the address typed, or the person's
    // or the class's number of links.
    // unknownReference: documentId names no document the check-in waits on.
    DeclareRefusals::using(RefusalCode::NotWaiting, RefusalCode::SessionCanceled, RefusalCode::AttendanceSubmitted, RefusalCode::RegistrationNotValid, RefusalCode::UnknownReference, RefusalCode::EmailNeeded, RefusalCode::OverLimit, RefusalCode::Unavailable),
    // A press sent twice with one key makes one request and sends one link, and the secret the first answer gave stands (API-4).
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A class's signature requests, to its instructors and an admin who reads its roster.
Route::get('/sessions/{sessionId}/signatureRequests', [ListSessionSignatureRequests::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'roster', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Anyone who holds a code reads its request with its secret; a wrong secret is recorded as a refused
// credential, and its refusal is counted as a failure of the class. The emailed link's token reads its one request without one: the operation is public, so it
// lists no scope, and checks the scope signatureRequestLink itself (SEC-32). A caller who reads the class's
// roster reads it without one.
Route::get('/signatureRequests/{signatureRequestId}', [ReadSignatureRequest::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.roster.view', 'events.roster.mine.view', 'members.signatureRequest.view'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
// Sign an agreement through a request with its code's secret, or the emailed link's token, which the
// operation checks itself, on the person's own phone.
Route::post('/signatureRequests/{signatureRequestId}/agreementSignatures', [SignSignatureRequestAgreement::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::SignatureRequestRefused, RefusalCode::UnknownReference, RefusalCode::SignerNeeded, RefusalCode::NotUnder18, RefusalCode::AlreadySigned, RefusalCode::VersionNotCurrent, RefusalCode::AudienceExcludes),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/sessions/{sessionId}/accessRecords', [ListSessionAccessRecords::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'registration'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
]);
// A key tied to hardware that holds the permission makes a signature request from the badge or the session pass
// a person scans at it (HW-12, HW-14): a check-in tablet's, pointed at a class or not, and a wall display's
// while its screen is Sign an agreement. A caller tied to no hardware is answered as not found. Each refusal counts against
// the key in the check-in class, shared with its check-ins, and a repeat answers the first request and its
// secret.
Route::post('/hardware/current/signatureRequests', [CreateHardwareSignatureRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::CheckIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CredentialNotAccepted, RefusalCode::AlreadySigned, RefusalCode::NotFound),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// The check-in tablets a class's page points (HW-11): asked of the class, by whoever checks people in to it,
// and the tablet in the path is resolved under the class, so seeing hardware is not asked.
Route::get('/sessions/{sessionId}/checkInTablets', [ListSessionCheckInTablets::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]), AlsoAsks::using('events.checkInTablet.mine.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::EventsRead),
]);
// Pointing a tablet already pointed here changes nothing, so a repeat is answered as it stands.
Route::post('/sessions/{sessionId}/checkInTablets', [PointCheckInTablet::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::EventsChange),
    DeclareRefusals::using(RefusalCode::TakenByAnother, RefusalCode::SessionCanceled, RefusalCode::SessionEnded),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
// A tablet that does not reach this class is answered the same, and nothing is written.
Route::delete('/sessions/{sessionId}/checkInTablets/{hardwareId}', [ReleaseCheckInTablet::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::EventsChange),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
