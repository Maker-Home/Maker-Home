<?php

/*
 * The operations of the class reviews tag (docs/design.md EVT-47): a review read and answered once by its
 * person or the link its notice carries, which the answer spends (SEC-32), its permission to quote withdrawn by its
 * person, every review listed for admins who view them, and what a course's reviews say, naming nobody, for
 * its instructors and those admins; and the pictures the person took at the class, added to the review while it
 * is open, seen by admins and the course's instructors, and shown on the course's page once an admin approves one.
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\ClassReviews\AddClassReviewPicture;
use App\Http\Controllers\Api\ClassReviews\ApproveClassReviewPicture;
use App\Http\Controllers\Api\ClassReviews\ChangeClassReview;
use App\Http\Controllers\Api\ClassReviews\ListClassReviews;
use App\Http\Controllers\Api\ClassReviews\ReadClassReview;
use App\Http\Controllers\Api\ClassReviews\ReadClassReviewPicture;
use App\Http\Controllers\Api\ClassReviews\ReadCourseClassReviewPicture;
use App\Http\Controllers\Api\ClassReviews\ReadCourseClassReviewSummary;
use App\Http\Controllers\Api\ClassReviews\RemoveClassReviewPicture;
use App\Http\Controllers\Api\ClassReviews\SubmitClassReview;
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
Route::get('/classReviews', [ListClassReviews::class, '__invoke'])->middleware([
    CheckPermission::byPath(), AlsoAsks::using('events.classReviewPicture.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The review's own person and the link its notice carries read it as well (SEC-32).
Route::get('/classReviews/{classReviewId}', [ReadClassReview::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::ClassReviewLink),
]);
// Only its person withdraws the permission to quote their words.
Route::patch('/classReviews/{classReviewId}', [ChangeClassReview::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('classReviewId'),
]);
// Its person, or the link its notice carries, which the answer spends (SEC-32). A review is answered once.
Route::post('/classReviews/{classReviewId}/submit', [SubmitClassReview::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::ClassReviewLink),
    DeclareRefusals::using(RefusalCode::AlreadyAnswered, RefusalCode::ReviewClosed, RefusalCode::InvalidArgument),
    RequireIfMatch::of('classReviewId'),
]);
// The course's instructors read it as well, through the relationship (PRM-15).
Route::get('/courses/{courseId}/classReviewSummary', [ReadCourseClassReviewSummary::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::CourseInstructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A review's pictures (EVT-47, SEC-17): added by its person, or the link its notice carries while it is open
// and unsent, one at a time, five at most; removed by its person, that link or an admin who removes pictures.
Route::post('/classReviews/{classReviewId}/pictures', [AddClassReviewPicture::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'classReviewPicture', onlyFor: [Relationship::Own, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::ClassReviewLink),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::ClassReviewPictureLimitReached, RefusalCode::ReviewClosed, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A picture sent twice by one press is added once (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// Approved or not, to its person, the link, an admin who views every review's pictures, and the instructors of
// the review's course, who see it with its class and apart from the review's words (PRM-15).
// Read under its own collection, so its address names no review (SEC-10).
Route::get('/classReviewPictures/{classReviewPictureId}', [ReadClassReviewPicture::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::ScopeSubject, Relationship::CourseInstructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::ClassReviewLink),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
Route::delete('/classReviews/{classReviewId}/pictures/{classReviewPictureId}', [RemoveClassReviewPicture::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'classReviewPicture', alsoFor: [Relationship::Own, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::ClassReviewLink),
    // A picture taken from the review's set of pictures is a row taken from a set, which takes no tag (API-26).
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
// An admin approves a picture for the course's page, from the picture's version: a repeat answers the first
// approval (PRM-1, API-4).
Route::post('/classReviews/{classReviewId}/pictures/{classReviewPictureId}/approve', [ApproveClassReviewPicture::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'classReviewPicture'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
    RequireIfMatch::of('classReviewPictureId'),
]);
// An approved picture of a course's classes' reviews, given to anyone while the course is not retired, a visitor
// too, as the course's own picture is (POR-8); any other id is answered as one nobody has (SEC-10). Counted
// against the address as every public read of a file is.
Route::get('/courses/{courseId}/classReviewPictures/{classReviewPictureId}', [ReadCourseClassReviewPicture::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.course.view', 'events.course.edit'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
