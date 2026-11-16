<?php

/*
 * The operations of the registrations tag (docs/design.md EVT-3, EVT-7, AGE-6, POR-8, ADM-1): registering
 * for an event and canceling, a person's own registrations, and who is registered for an event. Loaded
 * under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Registrations\CancelEventRegistration;
use App\Http\Controllers\Api\Registrations\ListEventRegistrations;
use App\Http\Controllers\Api\Registrations\ListPersonEventRegistrations;
use App\Http\Controllers\Api\Registrations\ReadEventRegistration;
use App\Http\Controllers\Api\Registrations\RegisterForEvent;
use App\Http\Controllers\Api\Registrations\RegisterPersonForEvent;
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
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::RegistrationNotHere, RefusalCode::EventCanceled, RefusalCode::EventEnded, RefusalCode::RegistrationClosed, RefusalCode::AudienceExcludes, RefusalCode::AgeLineExcludes, RefusalCode::GuardianNeeded, RefusalCode::AgreementNeeded, RefusalCode::AlreadyRegistered, RefusalCode::EventFull, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NoSavedMethod, RefusalCode::PluginNotOffered, RefusalCode::InChargeElsewhere, RefusalCode::NotFound),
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
Route::get('/eventRegistrations/{eventRegistrationId}', [ReadEventRegistration::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::PersonalToken),
]);
Route::post('/eventRegistrations/{eventRegistrationId}/cancellation', [CancelEventRegistration::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationCancel),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RegistrationClosed, RefusalCode::PaymentUnderWay, RefusalCode::NotRefundableHere, RefusalCode::PluginNotOffered, RefusalCode::CurrencyRefused, RefusalCode::UnknownReference, RefusalCode::RefundTooLarge, RefusalCode::PartRefundNotOffered, RefusalCode::RefundOrderLapsed),
    // A repeat answers what the first cancel gave back, and gives nothing back twice.
    KeepIdempotency::class,
]);
// A registrant the caller may not see is left out of the list (R129).
Route::get('/events/{eventId}/registrations', [ListEventRegistrations::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/events/{eventId}/registrations', [RegisterPersonForEvent::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    // A person the caller may not see is unknownReference, as one not on file (R129).
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::RegistrationNotHere, RefusalCode::EventCanceled, RefusalCode::EventEnded, RefusalCode::RegistrationClosed, RefusalCode::AudienceExcludes, RefusalCode::AgeLineExcludes, RefusalCode::GuardianNeeded, RefusalCode::AgreementNeeded, RefusalCode::AlreadyRegistered, RefusalCode::EventFull, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused, RefusalCode::NotFound),
    KeepIdempotency::class,
    // A repeat sent without a key would register the person twice, or leave two invoices (PAY-16).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
]);
