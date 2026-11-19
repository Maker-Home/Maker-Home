<?php

/*
 * The operations of the registrations tag (docs/design.md EVT-3, EVT-4, EVT-7, EVT-33, AGE-6, POR-8, ADM-1,
 * R524): registering for an event and canceling, sending a new class pass, buying seats as a purchase, the
 * holds of seats an admin sees and lets go, a person's own registrations, the press that proves a
 * registration's address, who is registered for an event, and taking a class's attendance: checking
 * people in, marking no-shows and who completed, the ID check step with the orientation photo (CERT-15),
 * and submitting it (EVT-9, EVT-10); and the event walk-in codes an instructor makes to let a person in at
 * the door (EVT-40); and a person acknowledging the warning for a missed class (EVT-21). Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Registrations\AcceptWaitlistOffer;
use App\Http\Controllers\Api\Registrations\AcknowledgeNoShow;
use App\Http\Controllers\Api\Registrations\CancelEventPurchase;
use App\Http\Controllers\Api\Registrations\CancelEventRegistration;
use App\Http\Controllers\Api\Registrations\ChangeEventCheckIn;
use App\Http\Controllers\Api\Registrations\CheckInRegistration;
use App\Http\Controllers\Api\Registrations\ClearRegistrationCompletion;
use App\Http\Controllers\Api\Registrations\ClearRegistrationNoShow;
use App\Http\Controllers\Api\Registrations\ConfirmRegistrationAddress;
use App\Http\Controllers\Api\Registrations\CreateEventWalkInCode;
use App\Http\Controllers\Api\Registrations\CreatePersonSignatureRequest;
use App\Http\Controllers\Api\Registrations\CreateSignatureRequest;
use App\Http\Controllers\Api\Registrations\JoinEventWaitlist;
use App\Http\Controllers\Api\Registrations\LeaveEventWaitlist;
use App\Http\Controllers\Api\Registrations\ListEventCheckIns;
use App\Http\Controllers\Api\Registrations\ListEventPurchases;
use App\Http\Controllers\Api\Registrations\ListEventRegistrations;
use App\Http\Controllers\Api\Registrations\ListEventSignatureRequests;
use App\Http\Controllers\Api\Registrations\ListEventWaitlistEntries;
use App\Http\Controllers\Api\Registrations\ListEventWalkInCodes;
use App\Http\Controllers\Api\Registrations\ListPersonEventRegistrations;
use App\Http\Controllers\Api\Registrations\ListPersonEventWaitlistEntries;
use App\Http\Controllers\Api\Registrations\ListPersonSignatureRequests;
use App\Http\Controllers\Api\Registrations\MarkRegistrationNoShow;
use App\Http\Controllers\Api\Registrations\ReadEventRegistration;
use App\Http\Controllers\Api\Registrations\ReadEventRegistrationPhoto;
use App\Http\Controllers\Api\Registrations\ReadEventWaitlistEntry;
use App\Http\Controllers\Api\Registrations\ReadEventWalkInCode;
use App\Http\Controllers\Api\Registrations\ReadSignatureRequest;
use App\Http\Controllers\Api\Registrations\RecordRegistrationIdentityCheck;
use App\Http\Controllers\Api\Registrations\RegisterForEvent;
use App\Http\Controllers\Api\Registrations\RegisterPersonForEvent;
use App\Http\Controllers\Api\Registrations\ReissueRegistrationPass;
use App\Http\Controllers\Api\Registrations\RemoveEventCheckIn;
use App\Http\Controllers\Api\Registrations\SetRegistrationCompletion;
use App\Http\Controllers\Api\Registrations\SetRegistrationOrientationPhoto;
use App\Http\Controllers\Api\Registrations\SignSignatureRequestAgreement;
use App\Http\Controllers\Api\Registrations\StartEventPurchase;
use App\Http\Controllers\Api\Registrations\SubmitEventAttendance;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Support\Facades\Route;

// A person the caller may not be given is answered not found, as an id that names nobody (R129).
Route::post('/people/{personId}/eventRegistrations', [RegisterForEvent::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsRegistrationRegister),
    // Its callers are always signed in, so each is counted as the person, never by the address (SEC-7).
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    // notFound is the charger's, for a payer merged away while the charge was on its way.
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::RegistrationNotHere, RefusalCode::EventCanceled, RefusalCode::EventEnded, RefusalCode::RegistrationClosed, RefusalCode::RegistrationBlocked, RefusalCode::AudienceExcludes, RefusalCode::AgeLineExcludes, RefusalCode::GuardianNeeded, RefusalCode::CertificationRequired, RefusalCode::GuestsNotAllowed, RefusalCode::AgreementNeeded, RefusalCode::AlreadyRegistered, RefusalCode::EventFull, RefusalCode::PaymentUnderWay, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::InChargeElsewhere, RefusalCode::NotFound, RefusalCode::WalkInCodeRefused, RefusalCode::PriceChanged),
    KeepIdempotency::class,
    // A repeat sent without a key would register, and charge for the seats, twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
]);
Route::get('/people/{personId}/eventRegistrations', [ListPersonEventRegistrations::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsRegistrationView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::PersonalToken),
]);
// The link that manages one registration reaches it alone, read and canceled (SEC-32).
Route::get('/eventRegistrations/{eventRegistrationId}', [ReadEventRegistration::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::PersonalToken, TokenScope::ManageRegistrationLink),
]);
Route::post('/eventRegistrations/{eventRegistrationId}/cancellation', [CancelEventRegistration::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationCancel),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::ManageRegistrationLink),
    DeclareRefusals::using(RefusalCode::RegistrationClosed, RefusalCode::RegistrationsRestOnThis, RefusalCode::PaymentUnderWay, RefusalCode::NotRefundableHere, RefusalCode::PluginNotOffered, RefusalCode::CurrencyRefused, RefusalCode::UnknownReference, RefusalCode::RefundTooLarge, RefusalCode::PartRefundNotOffered, RefusalCode::RefundOrderLapsed),
    // A repeat answers what the first cancel gave back, and gives nothing back twice.
    KeepIdempotency::class,
]);
// A new class pass in place of a lost one, sent to the address the confirmation went to and counted
// against the limit of mail to it (R57, R278). A repeat with the same key sends nothing more.
Route::post('/eventRegistrations/{eventRegistrationId}/passes', [ReissueRegistrationPass::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationReissuePass),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PassNotIssued, RefusalCode::OverLimit),
    KeepIdempotency::class,
    AnswerStatus::using(202),
]);
// A registrant the caller may not see is left out of the list (R129). An instructor of the class reads it too.
Route::get('/events/{eventId}/registrations', [ListEventRegistrations::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRosterView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The roster's photo of a person confirmed: for an admin who reads the roster, and an instructor of the
// event through the relationship alone. A person the roster does not give the caller is answered not found
// before the query is read.
Route::get('/eventRegistrations/{eventRegistrationId}/photo', [ReadEventRegistrationPhoto::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsRosterView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
Route::post('/events/{eventId}/registrations', [RegisterPersonForEvent::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    // A person the caller may not see is unknownReference, as one not on file (R129). A key alone is
    // unavailable while the update that keeps it as who registered has not run.
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::RegistrationNotHere, RefusalCode::EventCanceled, RefusalCode::EventEnded, RefusalCode::RegistrationClosed, RefusalCode::RegistrationBlocked, RefusalCode::AudienceExcludes, RefusalCode::AgeLineExcludes, RefusalCode::GuardianNeeded, RefusalCode::GuestsNotAllowed, RefusalCode::AgreementNeeded, RefusalCode::AlreadyRegistered, RefusalCode::EventFull, RefusalCode::PaymentUnderWay, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NotFound, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would register the person twice, or leave two invoices (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
]);
// The person, or their guardian, acknowledges the warning for a missed class (EVT-21). A repeat changes nothing.
Route::put('/eventRegistrations/{eventRegistrationId}/noShowAcknowledgment', [AcknowledgeNoShow::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationRegister),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotANoShow),
]);
// The press on the page the link in a purchase's confirmation opens, with that link's token alone (SEC-32).
Route::put('/eventRegistrations/{eventRegistrationId}/addressConfirmation', [ConfirmRegistrationAddress::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsRegistrationConfirmAddress),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::ConfirmRegistrationAddressLink),
]);
// Public: a caller nobody signed in buys seats, and a member pays with a card not saved (R524). The email
// typed is counted by the operation under the count every message to a typed address shares (SEC-14),
// since a signed-in caller types none.
Route::post('/events/{eventId}/purchases', [StartEventPurchase::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::NotFound, RefusalCode::UnknownReference, RefusalCode::OverLimit, RefusalCode::RegistrationNotHere, RefusalCode::EventCanceled, RefusalCode::EventEnded, RefusalCode::RegistrationClosed, RefusalCode::RegistrationBlocked, RefusalCode::EmailRefused, RefusalCode::AudienceExcludes, RefusalCode::AgeLineExcludes, RefusalCode::GuardianNeeded, RefusalCode::CertificationRequired, RefusalCode::GuestsNotAllowed, RefusalCode::AgreementNeeded, RefusalCode::AlreadyRegistered, RefusalCode::EventFull, RefusalCode::PaymentUnderWay, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::WalkInCodeRefused),
    KeepIdempotency::class,
    AnswerStatus::using(201),
]);
// The holds of seats at an event, which an admin sees and lets go (SEC-13). A purchase names nobody.
Route::get('/events/{eventId}/purchases', [ListEventPurchases::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A purchase of another event's is not found, as an id that names nothing.
Route::delete('/events/{eventId}/purchases/{purchaseId}', [CancelEventPurchase::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PaymentUnderWay),
]);
// Public: a person signed in, or a caller nobody signed in who sends an address, joins a full event's
// waitlist. The email typed is counted by the operation, as for buying seats (SEC-14).
Route::post('/events/{eventId}/waitlistEntries', [JoinEventWaitlist::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::NotFound, RefusalCode::OverLimit, RefusalCode::RegistrationNotHere, RefusalCode::EventCanceled, RefusalCode::EventEnded, RefusalCode::RegistrationClosed, RefusalCode::RegistrationBlocked, RefusalCode::EmailRefused, RefusalCode::AudienceExcludes, RefusalCode::CertificationRequired, RefusalCode::AlreadyRegistered, RefusalCode::EventNotFull),
    KeepIdempotency::class,
    AnswerStatus::using(201),
]);
// A place's link reaches that one place: read, left, and its offered seat taken (SEC-32).
Route::get('/eventWaitlistEntries/{eventWaitlistEntryId}', [ReadEventWaitlistEntry::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsWaitlistView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::WaitlistEntryLink),
]);
Route::delete('/eventWaitlistEntries/{eventWaitlistEntryId}', [LeaveEventWaitlist::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsWaitlistLeave),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::WaitlistEntryLink),
]);
Route::post('/eventWaitlistEntries/{eventWaitlistEntryId}/purchases', [AcceptWaitlistOffer::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsWaitlistAccept),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::WaitlistEntryLink),
    DeclareRefusals::using(RefusalCode::OfferRanOut, RefusalCode::UnknownReference, RefusalCode::OverLimit, RefusalCode::RegistrationNotHere, RefusalCode::EventCanceled, RefusalCode::EventEnded, RefusalCode::RegistrationClosed, RefusalCode::RegistrationBlocked, RefusalCode::EmailRefused, RefusalCode::AudienceExcludes, RefusalCode::AgeLineExcludes, RefusalCode::GuardianNeeded, RefusalCode::CertificationRequired, RefusalCode::GuestsNotAllowed, RefusalCode::AgreementNeeded, RefusalCode::AlreadyRegistered, RefusalCode::EventFull, RefusalCode::PaymentUnderWay, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused),
    KeepIdempotency::class,
    AnswerStatus::using(201),
]);
Route::get('/events/{eventId}/waitlistEntries', [ListEventWaitlistEntries::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/people/{personId}/eventWaitlistEntries', [ListPersonEventWaitlistEntries::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsWaitlistView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::PersonalToken),
]);
// Taking a class's attendance, by an instructor of the class or an admin who takes attendance (EVT-9, EVT-10).
// A tap on a name or a scan of a code, counted in a class of its own (POR-12).
Route::post('/events/{eventId}/checkIns', [CheckInRegistration::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsAttendanceTake),
    RateLimit::using(RateLimitClass::CheckIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::EventCanceled, RefusalCode::AttendanceSubmitted, RefusalCode::TooEarly, RefusalCode::RegistrationNotValid, RefusalCode::AlreadyCheckedIn, RefusalCode::NotRegistered, RefusalCode::CredentialNotAccepted, RefusalCode::OverLimit),
    KeepIdempotency::class,
    AnswerStatus::using(201),
]);
Route::get('/events/{eventId}/checkIns', [ListEventCheckIns::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRosterView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A change of a check-in or a mark: a person the roster does not give the caller is answered not found
// before the body is read.
Route::patch('/eventCheckIns/{eventCheckInId}', [ChangeEventCheckIn::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsAttendanceTake),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AttendanceSubmitted),
]);
Route::delete('/eventCheckIns/{eventCheckInId}', [RemoveEventCheckIn::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsAttendanceTake),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AttendanceSubmitted),
]);
Route::put('/eventRegistrations/{eventRegistrationId}/noShows/{meetingId}', [MarkRegistrationNoShow::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsAttendanceTake),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AttendanceSubmitted, RefusalCode::RegistrationNotValid, RefusalCode::AlreadyCheckedIn),
]);
Route::delete('/eventRegistrations/{eventRegistrationId}/noShows/{meetingId}', [ClearRegistrationNoShow::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsAttendanceTake),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AttendanceSubmitted, RefusalCode::RegistrationNotValid),
]);
Route::put('/eventRegistrations/{eventRegistrationId}/completion', [SetRegistrationCompletion::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsAttendanceTake),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::OwnRegistration, RefusalCode::AttendanceSubmitted, RefusalCode::RegistrationNotValid, RefusalCode::NotCheckedIn, RefusalCode::IdentityCheckNeeded),
]);
Route::delete('/eventRegistrations/{eventRegistrationId}/completion', [ClearRegistrationCompletion::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsAttendanceTake),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::OwnRegistration, RefusalCode::AttendanceSubmitted),
]);
// The ID check step of a class whose course grants a certification that requires an ID check (CERT-15):
// each asks the permission of its own, which an instructor of the class holds through the relationship
// alone, never by a key or a personal token, and an admin through a role; taking attendance gives neither.
// For a registration confirmed, and never for the caller's own. A person the roster does not give the caller
// is answered not found before the body is read. A repeat with the same key answers the first check.
Route::post('/eventRegistrations/{eventRegistrationId}/identityCheck', [RecordRegistrationIdentityCheck::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersIdentityCheckRecord),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::OwnRecord),
    KeepIdempotency::class,
    AnswerStatus::using(201),
]);
// An instructor sets one only for a person who has none; replacing one is an admin's, through a role.
Route::put('/eventRegistrations/{eventRegistrationId}/orientationPhoto', [SetRegistrationOrientationPhoto::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersOrientationPhotoSet),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::OwnRecord, RefusalCode::OrientationPhotoExists, RefusalCode::FileRefused, RefusalCode::Unavailable),
    AnswerStatus::using(204),
]);
// A repeat is answered as it stands and changes nothing.
Route::post('/events/{eventId}/attendanceSubmission', [SubmitEventAttendance::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsAttendanceTake),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::EventCanceled, RefusalCode::LastMeetingNotStarted, RefusalCode::IdentityCheckNeeded),
    KeepIdempotency::class,
]);
// An event walk-in code: an instructor of the event makes one, through the relationship alone while their
// second factor is live, counted a code made and never a refused call (EVT-40).
Route::post('/events/{eventId}/walkInCodes', [CreateEventWalkInCode::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsWalkInCodeMake),
    RateLimit::using(RateLimitClass::EventWalkInCode),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::EventCanceled, RefusalCode::RegistrationNotHere, RefusalCode::AttendanceSubmitted),
    // A press sent twice with one key makes one code, and the secret the first answer gave stands (API-4).
    KeepIdempotency::class,
    AnswerStatus::using(201),
]);
// An event's codes, to its instructors and an admin who reads its roster.
Route::get('/events/{eventId}/walkInCodes', [ListEventWalkInCodes::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRosterView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Anyone who holds a code reads it with its secret; a wrong secret is counted as a refused credential.
Route::get('/eventWalkInCodes/{eventWalkInCodeId}', [ReadEventWalkInCode::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
// Show code to sign, or Email the link: a code or links for one person who waits on the waiver, made by an
// instructor of the class through the relationship or an admin who takes any class's attendance (AGR-6). A
// person the roster does not give the caller is answered not found before the body is read. An address
// typed is counted by the operation, as for joining a waitlist (SEC-14).
Route::post('/eventCheckIns/{eventCheckInId}/signatureRequests', [CreateSignatureRequest::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsAttendanceTake),
    RateLimit::using(RateLimitClass::CheckIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    // registrationNotValid: the registration is not confirmed. agreementNeeded: the event asks the waiver,
    // and none is set up. overLimit: the address typed, or the person's or the class's number of links.
    DeclareRefusals::using(RefusalCode::NotWaiting, RefusalCode::EventCanceled, RefusalCode::AttendanceSubmitted, RefusalCode::RegistrationNotValid, RefusalCode::AgreementNeeded, RefusalCode::EmailNeeded, RefusalCode::OverLimit),
    // A press sent twice with one key makes one request and sends one link, and the secret the first answer gave stands (API-4).
    KeepIdempotency::class,
    AnswerStatus::using(201),
]);
// Show a code to sign, or email the link, at onboarding, for a person to sign one agreement on their own
// phone: only a role gives the permission, no relationship does, and only a person signed in presses. A
// person the caller may not see is answered not found, as an id that names nobody (R129). An address typed
// is counted by the operation, as for a check-in's request (SEC-14).
Route::post('/people/{personId}/signatureRequests', [CreatePersonSignatureRequest::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersAgreementRecordPaper),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    // noCredential: a key, which has no person behind the press. overLimit: the address typed, the person's
    // number of links for the agreement in a day, or the maker's in an hour.
    DeclareRefusals::using(RefusalCode::NoCredential, RefusalCode::UnknownReference, RefusalCode::GuardianNeeded, RefusalCode::AlreadySigned, RefusalCode::EmailNeeded, RefusalCode::OverLimit, RefusalCode::Unavailable),
    // A press sent twice with one key makes one request and sends one link, and the secret the first answer gave stands (API-4).
    KeepIdempotency::class,
    AnswerStatus::using(201),
]);
// The requests made for a person at onboarding, to an admin who records paper signatures for them.
Route::get('/people/{personId}/signatureRequests', [ListPersonSignatureRequests::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersAgreementRecordPaper),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A class's signature requests, to its instructors and an admin who reads its roster.
Route::get('/events/{eventId}/signatureRequests', [ListEventSignatureRequests::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRosterView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Anyone who holds a code reads its request with its secret; a wrong secret is counted as a refused
// credential. The emailed link's token reads its one request without one: the operation is public, so it
// lists no scope, and checks the scope signatureRequestLink itself (SEC-32). A caller who reads the class's
// roster reads it without one.
Route::get('/signatureRequests/{signatureRequestId}', [ReadSignatureRequest::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    // overLimit: an address past its number of refused credentials, each a wrong secret.
    DeclareRefusals::using(RefusalCode::OverLimit),
]);
// Sign the waiver through a request with its code's secret, or the emailed link's token, which the
// operation checks itself, on the person's own phone.
Route::post('/signatureRequests/{signatureRequestId}/agreementSignatures', [SignSignatureRequestAgreement::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    // overLimit: an address past its number of refused credentials, each a wrong secret.
    DeclareRefusals::using(RefusalCode::SignatureRequestRefused, RefusalCode::OverLimit, RefusalCode::UnknownReference, RefusalCode::VersionNotCurrent),
    KeepIdempotency::class,
]);
