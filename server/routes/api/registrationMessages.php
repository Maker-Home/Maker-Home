<?php

/*
 * The operations of the event registration messages tag (docs/design.md EVT-46): the messages about a
 * registration between its person's side and its class's instructors, listed and sent. Loaded under /api/v1 in
 * the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\RegistrationMessages\ListRegistrationMessages;
use App\Http\Controllers\Api\RegistrationMessages\MarkRegistrationMessagesRead;
use App\Http\Controllers\Api\RegistrationMessages\SendRegistrationMessage;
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

Route::get('/registrations/{registrationId}/messages', [ListRegistrationMessages::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'registrationMessage', alsoFor: [Relationship::Guardian, Relationship::Own, Relationship::Registrar, Relationship::ScopeSubject, Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::ManageRegistrationLink),
]);
// Whoever reads the thread marks it read to their person, so the roster counts what is unread to them. It sets a
// state, so a repeat changes nothing; an integration key alone marks nothing and is answered as made.
Route::put('/registrations/{registrationId}/messages/readMark', [MarkRegistrationMessagesRead::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'registrationMessage', action: 'view', alsoFor: [Relationship::Guardian, Relationship::Own, Relationship::Registrar, Relationship::ScopeSubject, Relationship::Instructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::ManageRegistrationLink),
    SetResponseStatus::using(204),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
// The messages about a registration (EVT-46), one thread between its person's side and the instructors named
// on its class. The person, a guardian, whoever registered and paid for them, the link that manages it, and an
// instructor named on the class until its time for messages passes, read and write it; an admin who manages
// events writes to both sides. A repeat with the same key writes one message.
Route::post('/registrations/{registrationId}/messages', [SendRegistrationMessage::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'registrationMessage', alsoFor: [Relationship::Guardian, Relationship::Own, Relationship::Registrar, Relationship::ScopeSubject, Relationship::Instructor]), AlsoAsks::using('events.registrationMessage.mine.create'),
    // Counted at the door by the messages a person wrote, the portal's and their replies alike.
    RateLimit::using(RateLimitClass::RegistrationMessage),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::ManageRegistrationLink),
    DeclareRefusals::using(RefusalCode::RegistrationNotValid, RefusalCode::MessagingClosed, RefusalCode::OverLimit),
    KeepIdempotency::class,
    // A repeat sent without a key would write the message, and tell its recipients, twice.
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
