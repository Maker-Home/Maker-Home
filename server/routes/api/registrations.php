<?php

/*
 * The operations of the registrations tag (docs/design.md EVT-3, EVT-4, EVT-7, EVT-33, AGE-6, POR-8, ADM-1,
 * R524): registering for an event and canceling, sending a new class pass, buying seats as a purchase, the
 * holds of seats an admin sees and lets go, a person's own registrations, the press that proves a
 * registration's address, who is registered for an event, and taking a class's attendance: checking
 * people in, marking no-shows and who completed, and submitting it (EVT-9, EVT-10); and the event walk-in
 * codes an instructor makes to let a person in at the door (EVT-40); and a person acknowledging the warning
 * for a missed class (EVT-21); an event's access records (EVT-37), a class's check-in tablets (HW-11), and
 * the requests for a signature that a tablet makes from a credential scanned at it (HW-12), which are a
 * class's check-in; changing a registration's pricing level (EVT-44); and the messages about a registration
 * between its person's side and its class's instructors (EVT-46). Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Registrations\AcceptWaitlistOffer;
use App\Http\Controllers\Api\Registrations\AcknowledgeNoShow;
use App\Http\Controllers\Api\Registrations\CancelEventPurchase;
use App\Http\Controllers\Api\Registrations\CancelEventRegistration;
use App\Http\Controllers\Api\Registrations\ChangeEventCheckIn;
use App\Http\Controllers\Api\Registrations\ChangeEventRegistrationPricingLevel;
use App\Http\Controllers\Api\Registrations\CheckInRegistration;
use App\Http\Controllers\Api\Registrations\ClearRegistrationCompletion;
use App\Http\Controllers\Api\Registrations\ClearRegistrationNoShow;
use App\Http\Controllers\Api\Registrations\ConfirmRegistrationAddress;
use App\Http\Controllers\Api\Registrations\CreateEventWalkInCode;
use App\Http\Controllers\Api\Registrations\CreateHardwareSignatureRequest;
use App\Http\Controllers\Api\Registrations\CreateSignatureRequest;
use App\Http\Controllers\Api\Registrations\JoinEventWaitlist;
use App\Http\Controllers\Api\Registrations\LeaveEventWaitlist;
use App\Http\Controllers\Api\Registrations\ListEventAccessRecords;
use App\Http\Controllers\Api\Registrations\ListEventCheckIns;
use App\Http\Controllers\Api\Registrations\ListEventCheckInTablets;
use App\Http\Controllers\Api\Registrations\ListEventPurchases;
use App\Http\Controllers\Api\Registrations\ListEventRegistrationMessages;
use App\Http\Controllers\Api\Registrations\ListEventRegistrations;
use App\Http\Controllers\Api\Registrations\ListEventSignatureRequests;
use App\Http\Controllers\Api\Registrations\ListEventWaitlistEntries;
use App\Http\Controllers\Api\Registrations\ListEventWalkInCodes;
use App\Http\Controllers\Api\Registrations\ListPersonEventRegistrations;
use App\Http\Controllers\Api\Registrations\ListPersonEventWaitlistEntries;
use App\Http\Controllers\Api\Registrations\MarkRegistrationNoShow;
use App\Http\Controllers\Api\Registrations\PointCheckInTablet;
use App\Http\Controllers\Api\Registrations\ReadEventRegistration;
use App\Http\Controllers\Api\Registrations\ReadEventRegistrationPhoto;
use App\Http\Controllers\Api\Registrations\ReadEventWaitlistEntry;
use App\Http\Controllers\Api\Registrations\ReadEventWalkInCode;
use App\Http\Controllers\Api\Registrations\ReadSignatureRequest;
use App\Http\Controllers\Api\Registrations\RegisterForEvent;
use App\Http\Controllers\Api\Registrations\RegisterPersonForEvent;
use App\Http\Controllers\Api\Registrations\ReissueRegistrationPass;
use App\Http\Controllers\Api\Registrations\ReleaseCheckInTablet;
use App\Http\Controllers\Api\Registrations\RemoveEventCheckIn;
use App\Http\Controllers\Api\Registrations\SearchEventRegistrations;
use App\Http\Controllers\Api\Registrations\SendRegistrationMessage;
use App\Http\Controllers\Api\Registrations\SetRegistrationCompletion;
use App\Http\Controllers\Api\Registrations\SignSignatureRequestAgreement;
use App\Http\Controllers\Api\Registrations\StartEventPurchase;
use App\Http\Controllers\Api\Registrations\SubmitEventAttendance;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// A person the caller may not be given is answered not found, as an id that names nobody (R129).
Route::post('/people/{personId}/eventRegistrations', [RegisterForEvent::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Guardian, Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer], addressesPerson: []), AlsoAsks::using('money.invoiceAdjustment.create', 'money.invoice.pay'),
    // Its callers are always signed in, so each is counted as the person, never by the address (SEC-7).
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    // notFound is the charger's, for a payer merged away while the charge was on its way.
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::RegistrationNotHere, RefusalCode::EventCanceled, RefusalCode::EventEnded, RefusalCode::RegistrationClosed, RefusalCode::RegistrationBlocked, RefusalCode::NotInGoodStanding, RefusalCode::AudienceExcludes, RefusalCode::AgeLineExcludes, RefusalCode::GuardianNeeded, RefusalCode::CertificationRequired, RefusalCode::GuestsNotAllowed, RefusalCode::AlreadyRegistered, RefusalCode::EventFull, RefusalCode::PricingLevelSoldOut, RefusalCode::PaymentUnderWay, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::InChargeElsewhere, RefusalCode::NotFound, RefusalCode::WalkInCodeRefused, RefusalCode::PriceChanged, RefusalCode::CodeRefused, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would register, and charge for the seats, twice (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/people/{personId}/eventRegistrations', [ListPersonEventRegistrations::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Guardian, Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer, Relationship::Registrar, Relationship::ScopeSubject], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The link that manages one registration reaches it alone, read and canceled; the link that appeals a
// no-show reads that one registration and its no-show (SEC-32).
Route::get('/eventRegistrations/{eventRegistrationId}', [ReadEventRegistration::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Guardian, Relationship::HouseholdAdult, Relationship::Own, Relationship::Payer, Relationship::Registrar, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::ManageRegistrationLink, TokenScope::NoShowAppealLink),
]);
Route::post('/eventRegistrations/{eventRegistrationId}/cancel', [CancelEventRegistration::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Guardian, Relationship::Own, Relationship::Registrar, Relationship::ScopeSubject]), AlsoAsks::using('events.eventRegistration.mine.cancel'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::ManageRegistrationLink),
    DeclareRefusals::using(RefusalCode::RegistrationClosed, RefusalCode::RegistrationsRestOnThis, RefusalCode::PaymentUnderWay, RefusalCode::NotRefundableHere, RefusalCode::PluginNotOffered, RefusalCode::CurrencyRefused, RefusalCode::UnknownReference, RefusalCode::RefundTooLarge, RefusalCode::PartRefundNotOffered, RefusalCode::RefundOrderLapsed, RefusalCode::PaymentDisputed, RefusalCode::Unavailable),
    // A repeat answers what the first cancel gave back, and gives nothing back twice.
    KeepIdempotency::class,
    RequireIfMatch::of('eventRegistrationId'),
]);
// The messages about a registration (EVT-46), one thread between its person's side and the instructors named
// on its class. The person, a guardian, whoever registered and paid for them, the link that manages it, and an
// instructor named on the class until its time for messages passes, read and write it; an admin who manages
// events writes to both sides. A repeat with the same key writes one message.
Route::post('/eventRegistrations/{eventRegistrationId}/messages', [SendRegistrationMessage::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventRegistrationMessage', alsoFor: [Relationship::Guardian, Relationship::Own, Relationship::Registrar, Relationship::ScopeSubject, Relationship::Instructor]), AlsoAsks::using('events.eventRegistrationMessage.mine.create'),
    // Counted at the door by the messages a person wrote, the portal's and their replies alike.
    RateLimit::using(RateLimitClass::RegistrationMessage),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::ManageRegistrationLink),
    DeclareRefusals::using(RefusalCode::RegistrationNotValid, RefusalCode::MessagingClosed, RefusalCode::OverLimit),
    KeepIdempotency::class,
    // A repeat sent without a key would write the message, and tell its recipients, twice.
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/eventRegistrations/{eventRegistrationId}/messages', [ListEventRegistrationMessages::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventRegistrationMessage', alsoFor: [Relationship::Guardian, Relationship::Own, Relationship::Registrar, Relationship::ScopeSubject, Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::ManageRegistrationLink),
]);
// A change of the pricing level (EVT-44): by the person, their guardian or whoever registered and paid for them,
// until the time the event sets; by an admin who manages events, and an instructor of the class, until attendance
// is submitted. A repeat answers what the first change did, and gives nothing back or opens nothing twice.
Route::post('/eventRegistrations/{eventRegistrationId}/changePricingLevel', [ChangeEventRegistrationPricingLevel::class, '__invoke'])->middleware([
    // money.invoice.pay: asked of a caller who is not the payer and charges the payer's saved method (PAY-19).
    CheckPermission::byPath(alsoFor: [Relationship::Guardian, Relationship::Own, Relationship::Registrar, Relationship::Instructor]), AlsoAsks::using('money.invoice.pay'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    // notFound: a payer merged away meanwhile. The rest: what the refunds part and the purchases part refuse.
    DeclareRefusals::using(RefusalCode::RegistrationNotValid, RefusalCode::EventCanceled, RefusalCode::PricingLevelChangeNotAllowed, RefusalCode::PricingLevelChangeClosed, RefusalCode::AttendanceSubmitted, RefusalCode::UnknownReference, RefusalCode::PricingLevelSoldOut, RefusalCode::PaymentUnderWay, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::OverLimit, RefusalCode::NotRefundableHere, RefusalCode::PluginNotOffered, RefusalCode::RefundTooLarge, RefusalCode::PartRefundNotOffered, RefusalCode::RefundOrderLapsed, RefusalCode::PaymentDisputed, RefusalCode::NotFound, RefusalCode::Unavailable, RefusalCode::PriceChanged, RefusalCode::NoSavedMethod, RefusalCode::InChargeElsewhere, RefusalCode::NothingOwed, RefusalCode::ReauthenticationNeeded),
    KeepIdempotency::class,
    // A repeat sent without a key would give back, open a purchase of the difference, or charge the saved method, twice (API-4).
    RequireIdempotencyKey::class,
    RequireIfMatch::of('eventRegistrationId'),
]);
// A new class pass in place of a lost one, sent to the address the confirmation went to and counted
// against the limit of mail to it (R57, R278). A repeat with the same key sends nothing more.
Route::post('/eventRegistrations/{eventRegistrationId}/reissuePass', [ReissueRegistrationPass::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Guardian, Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PassNotIssued, RefusalCode::OverLimit),
    KeepIdempotency::class,
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
// A registrant the caller may not see is left out of the list (R129). An instructor of the class reads it too.
Route::get('/events/{eventId}/registrations', [ListEventRegistrations::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventRoster', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The roster's photo of a person confirmed: for an admin who reads the roster, and an instructor of the
// event through the relationship alone. A person the roster does not give the caller is answered not found
// before the query is read.
Route::get('/eventRegistrations/{eventRegistrationId}/photo', [ReadEventRegistrationPhoto::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventRoster', alsoFor: [Relationship::Instructor]), AlsoAsks::using('members.person.view'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
Route::post('/events/{eventId}/registrations', [RegisterPersonForEvent::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventRegistration'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    // A person the caller may not see is unknownReference, as one not on file (R129). A key alone is
    // unavailable while the update that keeps it as who registered has not run.
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::RegistrationNotHere, RefusalCode::EventCanceled, RefusalCode::EventEnded, RefusalCode::RegistrationClosed, RefusalCode::RegistrationBlocked, RefusalCode::NotInGoodStanding, RefusalCode::AudienceExcludes, RefusalCode::AgeLineExcludes, RefusalCode::GuardianNeeded, RefusalCode::GuestsNotAllowed, RefusalCode::AlreadyRegistered, RefusalCode::EventFull, RefusalCode::PricingLevelSoldOut, RefusalCode::PaymentUnderWay, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NotFound, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would register the person twice, or leave two invoices (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// The person, or their guardian, acknowledges the warning for a missed class (EVT-21). A repeat changes nothing.
Route::post('/eventRegistrations/{eventRegistrationId}/acknowledgeNoShow', [AcknowledgeNoShow::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Guardian, Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotANoShow),
    RequireIfMatch::of('eventRegistrationId'),
]);
// The press on the page the link in a purchase's confirmation opens, with that link's token alone (SEC-32).
// That token reads no registration, so it is asked no tag; a second press answers the first and changes nothing.
Route::post('/eventRegistrations/{eventRegistrationId}/confirmAddress', [ConfirmRegistrationAddress::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::ConfirmRegistrationAddressLink),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
// Public: a caller nobody signed in buys seats, and a member pays with a card not saved (R524). The email
// typed is counted by the operation under the count every message to a typed address shares (SEC-14),
// since a signed-in caller types none.
Route::post('/events/{eventId}/purchases', [StartEventPurchase::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.event.view', 'events.eventRegistration.mine.create'),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::NotFound, RefusalCode::PermissionMissing, RefusalCode::UnknownReference, RefusalCode::OverLimit, RefusalCode::RegistrationNotHere, RefusalCode::EventCanceled, RefusalCode::EventEnded, RefusalCode::RegistrationClosed, RefusalCode::RegistrationBlocked, RefusalCode::NotInGoodStanding, RefusalCode::EmailRefused, RefusalCode::AudienceExcludes, RefusalCode::AgeLineExcludes, RefusalCode::GuardianNeeded, RefusalCode::CertificationRequired, RefusalCode::GuestsNotAllowed, RefusalCode::AlreadyRegistered, RefusalCode::EventFull, RefusalCode::PricingLevelSoldOut, RefusalCode::PaymentUnderWay, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::WalkInCodeRefused),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// The holds of seats at an event, which an admin sees and lets go (SEC-13). A purchase names nobody.
Route::get('/events/{eventId}/purchases', [ListEventPurchases::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventPurchase'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A purchase of another event's is not found, as an id that names nothing.
Route::delete('/events/{eventId}/purchases/{purchaseId}', [CancelEventPurchase::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventPurchase'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PaymentUnderWay),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
// Public: a person signed in, or a caller nobody signed in who sends an address, joins a full event's
// waitlist. The email typed is counted by the operation, as for buying seats (SEC-14).
Route::post('/events/{eventId}/waitlistEntries', [JoinEventWaitlist::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.event.view'),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::NotFound, RefusalCode::PermissionMissing, RefusalCode::UnknownReference, RefusalCode::OverLimit, RefusalCode::RegistrationNotHere, RefusalCode::EventCanceled, RefusalCode::EventEnded, RefusalCode::RegistrationClosed, RefusalCode::RegistrationBlocked, RefusalCode::EmailRefused, RefusalCode::AudienceExcludes, RefusalCode::CertificationRequired, RefusalCode::AlreadyRegistered, RefusalCode::EventNotFull),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A place's link reaches that one place: read, left, and its offered seat taken (SEC-32).
Route::get('/eventWaitlistEntries/{eventWaitlistEntryId}', [ReadEventWaitlistEntry::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::WaitlistEntryLink),
]);
Route::delete('/eventWaitlistEntries/{eventWaitlistEntryId}', [LeaveEventWaitlist::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::WaitlistEntryLink),
    DeclareRefusals::using(RefusalCode::Unavailable),
    RequireIfMatch::of('eventWaitlistEntryId'),
]);
Route::post('/eventWaitlistEntries/{eventWaitlistEntryId}/purchases', [AcceptWaitlistOffer::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'waitlistPurchase', alsoFor: [Relationship::Own, Relationship::ScopeSubject]), AlsoAsks::using('events.eventRegistration.mine.create'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::WaitlistEntryLink),
    DeclareRefusals::using(RefusalCode::OfferRanOut, RefusalCode::UnknownReference, RefusalCode::OverLimit, RefusalCode::RegistrationNotHere, RefusalCode::EventCanceled, RefusalCode::EventEnded, RefusalCode::RegistrationClosed, RefusalCode::RegistrationBlocked, RefusalCode::NotInGoodStanding, RefusalCode::EmailRefused, RefusalCode::AudienceExcludes, RefusalCode::AgeLineExcludes, RefusalCode::GuardianNeeded, RefusalCode::CertificationRequired, RefusalCode::GuestsNotAllowed, RefusalCode::AlreadyRegistered, RefusalCode::EventFull, RefusalCode::PricingLevelSoldOut, RefusalCode::PaymentUnderWay, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/events/{eventId}/waitlistEntries', [ListEventWaitlistEntries::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventWaitlistEntry'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/people/{personId}/eventWaitlistEntries', [ListPersonEventWaitlistEntries::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::ScopeSubject], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Checking a person in, by an instructor of the class, an admin who checks people in to any class, or a
// check-in tablet pointed at the class (EVT-9, HW-11). A tap on a name or a scan of a code, counted in a
// class of its own (POR-12).
Route::post('/events/{eventId}/checkIns', [CheckInRegistration::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventCheckIn', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::CheckIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::EventCanceled, RefusalCode::AttendanceSubmitted, RefusalCode::TooEarly, RefusalCode::RegistrationNotValid, RefusalCode::AlreadyCheckedIn, RefusalCode::NotRegistered, RefusalCode::CredentialNotAccepted),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// Finding a person registered for a class by a typed name, at most five, for a tap that checks them in: a
// check-in tablet's way to a name without the roster (EVT-9, HW-11), counted in the check-in's class.
Route::get('/events/{eventId}/registrationSearch', [SearchEventRegistrations::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventRegistrationSearch', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::CheckIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::EventsRead),
]);
Route::get('/events/{eventId}/checkIns', [ListEventCheckIns::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventRoster', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A change of a check-in or a mark: a person the roster does not give the caller is answered not found
// before the body is read.
Route::patch('/eventCheckIns/{eventCheckInId}', [ChangeEventCheckIn::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AttendanceSubmitted),
    RequireIfMatch::of('eventCheckInId'),
]);
Route::delete('/eventCheckIns/{eventCheckInId}', [RemoveEventCheckIn::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AttendanceSubmitted),
    RequireIfMatch::of('eventCheckInId'),
]);
Route::put('/eventRegistrations/{eventRegistrationId}/noShows/{meetingId}', [MarkRegistrationNoShow::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventAttendance', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AttendanceSubmitted, RefusalCode::RegistrationNotValid, RefusalCode::AlreadyCheckedIn),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
Route::delete('/eventRegistrations/{eventRegistrationId}/noShows/{meetingId}', [ClearRegistrationNoShow::class, '__invoke'])->middleware([
    CheckPermission::partOf('eventAttendance', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AttendanceSubmitted, RefusalCode::RegistrationNotValid),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
// A mark of completion, and its clearing, take the tag of any shape of the registration the caller is given, the
// person's row of the roster among them, which an instructor of the class is given as an admin is, and answer that row.
Route::put('/eventRegistrations/{eventRegistrationId}/completion', [SetRegistrationCompletion::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventAttendance', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::OwnRegistration, RefusalCode::AttendanceSubmitted, RefusalCode::RegistrationNotValid, RefusalCode::NotCheckedIn, RefusalCode::RequirementsNotMet, RefusalCode::Unavailable),
    RequireIfMatch::of('eventRegistrationId'),
]);
Route::delete('/eventRegistrations/{eventRegistrationId}/completion', [ClearRegistrationCompletion::class, '__invoke'])->middleware([
    CheckPermission::partOf('eventAttendance', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::OwnRegistration, RefusalCode::AttendanceSubmitted),
    RequireIfMatch::of('eventRegistrationId'),
]);
// A repeat is answered as it stands and changes nothing.
Route::post('/events/{eventId}/submitAttendance', [SubmitEventAttendance::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::EventCanceled, RefusalCode::LastMeetingNotStarted, RefusalCode::RequirementsNotMet, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIfMatch::of('eventId'),
]);
// An event walk-in code: an instructor of the event makes one, through the relationship alone while their
// second factor is live, counted a code made and never a refused call (EVT-40).
Route::post('/events/{eventId}/walkInCodes', [CreateEventWalkInCode::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventWalkInCode', onlyFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::EventWalkInCode),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::EventCanceled, RefusalCode::RegistrationNotHere, RefusalCode::AttendanceSubmitted),
    // A press sent twice with one key makes one code, and the secret the first answer gave stands (API-4).
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// An event's codes, to its instructors and an admin who reads its roster.
Route::get('/events/{eventId}/walkInCodes', [ListEventWalkInCodes::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventRoster', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Anyone who holds a code reads it with its secret; a wrong secret is recorded as a refused credential, and
// its refusal is counted as a failure of the class.
Route::get('/eventWalkInCodes/{eventWalkInCodeId}', [ReadEventWalkInCode::class, '__invoke'])->middleware([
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
Route::post('/eventCheckIns/{eventCheckInId}/signatureRequests', [CreateSignatureRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'checkInSignatureRequest', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::CheckIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    // registrationNotValid: the registration is not confirmed. overLimit: the address typed, or the person's
    // or the class's number of links.
    // unknownReference: documentId names no document the check-in waits on.
    DeclareRefusals::using(RefusalCode::NotWaiting, RefusalCode::EventCanceled, RefusalCode::AttendanceSubmitted, RefusalCode::RegistrationNotValid, RefusalCode::UnknownReference, RefusalCode::EmailNeeded, RefusalCode::OverLimit, RefusalCode::Unavailable),
    // A press sent twice with one key makes one request and sends one link, and the secret the first answer gave stands (API-4).
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A class's signature requests, to its instructors and an admin who reads its roster.
Route::get('/events/{eventId}/signatureRequests', [ListEventSignatureRequests::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventRoster', alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Anyone who holds a code reads its request with its secret; a wrong secret is recorded as a refused
// credential, and its refusal is counted as a failure of the class. The emailed link's token reads its one request without one: the operation is public, so it
// lists no scope, and checks the scope signatureRequestLink itself (SEC-32). A caller who reads the class's
// roster reads it without one.
Route::get('/signatureRequests/{signatureRequestId}', [ReadSignatureRequest::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.eventRoster.view', 'events.eventRoster.mine.view', 'members.signatureRequest.view'),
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
Route::get('/events/{eventId}/accessRecords', [ListEventAccessRecords::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'eventRegistration'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
]);
// A check-in tablet's key makes a signature request from the badge or the class pass a person scans at it
// (HW-12), pointed at a class or not: any other caller is answered as not found. Each refusal counts against
// the key in the check-in class, shared with its check-ins, and a repeat answers the first request and its
// secret.
Route::post('/hardware/current/signatureRequests', [CreateHardwareSignatureRequest::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::CheckIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CredentialNotAccepted, RefusalCode::AlreadySigned, RefusalCode::NotFound),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// The check-in tablets a class's page points (HW-11): asked of the class, by whoever checks people in to it,
// and the tablet in the path is resolved under the class, so seeing hardware is not asked.
Route::get('/events/{eventId}/checkInTablets', [ListEventCheckInTablets::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]), AlsoAsks::using('events.checkInTablet.mine.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::EventsRead),
]);
// Pointing a tablet already pointed here changes nothing, so a repeat is answered as it stands.
Route::post('/events/{eventId}/checkInTablets', [PointCheckInTablet::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::EventsChange),
    DeclareRefusals::using(RefusalCode::TakenByAnother, RefusalCode::EventCanceled, RefusalCode::EventEnded),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
// A tablet that does not reach this class is answered the same, and nothing is written.
Route::delete('/events/{eventId}/checkInTablets/{hardwareId}', [ReleaseCheckInTablet::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Instructor]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::EventsChange),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
