<?php

/*
 * The operations of the class reviews tag (docs/design.md EVT-47): a review read and answered once by its
 * person or the link its notice carries, which the answer spends (SEC-32), its permission to quote withdrawn by its
 * person, every review listed for admins who view them, and what a course's reviews say, naming nobody, for
 * its instructors and those admins.
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\ClassReviews\ChangeClassReview;
use App\Http\Controllers\Api\ClassReviews\ListClassReviews;
use App\Http\Controllers\Api\ClassReviews\ReadClassReview;
use App\Http\Controllers\Api\ClassReviews\ReadCourseClassReviewSummary;
use App\Http\Controllers\Api\ClassReviews\SubmitClassReview;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/classReviews', [ListClassReviews::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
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
    DeclareRefusals::using(RefusalCode::AlreadyAnswered, RefusalCode::ReviewClosed, RefusalCode::Malformed),
    RequireIfMatch::of('classReviewId'),
]);
// The course's instructors read it as well, through the relationship (PRM-15).
Route::get('/courses/{courseId}/classReviewSummary', [ReadCourseClassReviewSummary::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::CourseInstructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
