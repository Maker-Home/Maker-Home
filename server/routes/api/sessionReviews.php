<?php

/*
 * The operations of the session reviews tag (EVT-47): a review read and answered once by its person or the
 * link its notice carries, which the answer spends (SEC-32), its permission to quote withdrawn by its
 * person, every review listed for admins who view them, and what a program's reviews say, naming nobody,
 * for its instructors and those admins; and the pictures the person took at the class, added to the review
 * while it is open, seen by admins and the program's instructors, and shown on the program's page once an
 * admin approves one.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\SessionReviews\AddSessionReviewPicture;
use App\Http\Controllers\Api\SessionReviews\ApproveSessionReviewPicture;
use App\Http\Controllers\Api\SessionReviews\ChangeSessionReview;
use App\Http\Controllers\Api\SessionReviews\ListProgramReviewedSessions;
use App\Http\Controllers\Api\SessionReviews\ListSessionReviews;
use App\Http\Controllers\Api\SessionReviews\ReadProgramReviewPicture;
use App\Http\Controllers\Api\SessionReviews\ReadProgramReviewSummary;
use App\Http\Controllers\Api\SessionReviews\ReadSessionReview;
use App\Http\Controllers\Api\SessionReviews\ReadSessionReviewPicture;
use App\Http\Controllers\Api\SessionReviews\RemoveSessionReviewPicture;
use App\Http\Controllers\Api\SessionReviews\SubmitSessionReview;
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

// The filter on pictures is taken from a caller who sees every review's pictures, which its code asks.
Route::get('/sessionReviews', [ListSessionReviews::class, '__invoke'])->middleware([
    CheckPermission::byPath(), AlsoAsks::using('events.sessionReviewPicture.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The review's own person and the link its notice carries read it as well (SEC-32).
Route::get('/sessionReviews/{sessionReviewId}', [ReadSessionReview::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::SessionReviewLink),
]);
// Only its person withdraws the permission to quote their words.
Route::patch('/sessionReviews/{sessionReviewId}', [ChangeSessionReview::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('sessionReviewId'),
]);
// Its person, or the link its notice carries, which the answer spends (SEC-32). A review is answered once.
Route::post('/sessionReviews/{sessionReviewId}/submit', [SubmitSessionReview::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::SessionReviewLink),
    DeclareRefusals::using(RefusalCode::AlreadyAnswered, RefusalCode::ReviewClosed, RefusalCode::InvalidArgument),
    RequireIfMatch::of('sessionReviewId'),
]);
// The program's instructors read it as well, through the relationship (PRM-15).
Route::get('/programs/{programId}/sessionReviewSummary', [ReadProgramReviewSummary::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::ProgramInstructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/programs/{programId}/reviewedSessions', [ListProgramReviewedSessions::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'sessionReviewSummary', alsoFor: [Relationship::ProgramInstructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A review's pictures (EVT-47, SEC-17): added by its person, or the link its notice carries while it is open
// and unsent, one at a time, five at most; removed by its person, that link or an admin who removes pictures.
Route::post('/sessionReviews/{sessionReviewId}/pictures', [AddSessionReviewPicture::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'sessionReviewPicture', onlyFor: [Relationship::Own, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::SessionReviewLink),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::ReviewPictureLimitReached, RefusalCode::ReviewClosed, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A picture sent twice by one press is added once (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// Approved or not, to its person, the link, an admin who views every review's pictures, and the instructors of
// the review's program, who see it with its class and apart from the review's words (PRM-15).
// Read under its own collection, so its address names no review (SEC-10).
Route::get('/sessionReviewPictures/{sessionReviewPictureId}', [ReadSessionReviewPicture::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::ScopeSubject, Relationship::ProgramInstructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::SessionReviewLink),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
Route::delete('/sessionReviews/{sessionReviewId}/pictures/{sessionReviewPictureId}', [RemoveSessionReviewPicture::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'sessionReviewPicture', alsoFor: [Relationship::Own, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::SessionReviewLink),
    // A picture taken from the review's set of pictures is a row taken from a set, which takes no tag (API-26).
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
// An admin approves a picture for the program's page, from the picture's version: a repeat answers the first
// approval (PRM-1, API-4).
Route::post('/sessionReviews/{sessionReviewId}/pictures/{sessionReviewPictureId}/approve', [ApproveSessionReviewPicture::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'sessionReviewPicture'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
    RequireIfMatch::of('sessionReviewPictureId'),
]);
// An approved picture of a program's classes' reviews, given to anyone while the program is not retired, a visitor
// too, as the program's own picture is (POR-8); any other id is answered as one nobody has (SEC-10). Counted
// against the address as every public read of a file is.
Route::get('/programs/{programId}/sessionReviewPictures/{sessionReviewPictureId}', [ReadProgramReviewPicture::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.program.view', 'events.program.edit'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
