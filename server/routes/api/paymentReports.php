<?php

/*
 * The operations of the payment reports tag (PAY-11, PAY-14): the disputes payment companies reported,
 * listed, read and noted.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\PaymentReports\AddDisputeNote;
use App\Http\Controllers\Api\PaymentReports\ListDisputeNotes;
use App\Http\Controllers\Api\PaymentReports\ListDisputes;
use App\Http\Controllers\Api\PaymentReports\ReadDispute;
use App\Http\Controllers\Api\PaymentReports\ReadDisputeNeighbors;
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

Route::get('/disputes', [ListDisputes::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/disputes/{disputeId}', [ReadDispute::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A dispute's notes, which name the admins who wrote them, read by a caller who sees the payer's admin class, which
// the operation asks of the payer the dispute names (SEC-10).
Route::get('/disputes/{disputeId}/notes', [ListDisputeNotes::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'dispute'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A dispute's place in the list of disputes, read as the list is: under its permission, only to a caller who
// sees every payer's money and name; one whose payer the caller may not be given is refused, as an id that
// names nothing is (ADM-1, SEC-10).
Route::get('/disputes/{disputeId}/neighbors', [ReadDisputeNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'dispute', addressesPerson: [VisibilityClass::Money]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/disputes/{disputeId}/notes', [AddDisputeNote::class, '__invoke'])->middleware([
    CheckPermission::partOf('dispute'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would write the note twice.
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
