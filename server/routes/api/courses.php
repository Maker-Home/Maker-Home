<?php

/*
 * The operations of the courses tag (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13, CERT-11, EVT-17): the
 * courses, the reusable definitions of classes, which the admins who schedule events read, make, change and
 * retire, with their defaults and their lines for the age bands, and each course's list of instructors. A
 * person signed in also reads the courses they can come to, a person on a course's list of instructors
 * changes its description and picture (EVT-11), and the roster types a course chooses among are listed.
 * Three are public: the list of courses, the read of a course and a course's picture, which a visitor reads
 * for the Classes page (POR-8). Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Courses\AddCourseInstructor;
use App\Http\Controllers\Api\Courses\ChangeCourse;
use App\Http\Controllers\Api\Courses\ChangeCourseInstructor;
use App\Http\Controllers\Api\Courses\ChangeCourseText;
use App\Http\Controllers\Api\Courses\CreateCourse;
use App\Http\Controllers\Api\Courses\ListCourseInstructors;
use App\Http\Controllers\Api\Courses\ListCourses;
use App\Http\Controllers\Api\Courses\ListRosterTypes;
use App\Http\Controllers\Api\Courses\ReadCourse;
use App\Http\Controllers\Api\Courses\ReadCourseNeighbors;
use App\Http\Controllers\Api\Courses\ReadCoursePicture;
use App\Http\Controllers\Api\Courses\RemoveCourseInstructor;
use App\Http\Controllers\Api\Courses\RemoveCoursePicture;
use App\Http\Controllers\Api\Courses\RetireCourse;
use App\Http\Controllers\Api\Courses\SetCoursePicture;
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

// Anyone reads the courses: a visitor those for everyone whole and those for members short, a person the courses
// they can come to, and an admin who holds the permission every course (POR-8, EVT-17).
Route::get('/courses', [ListCourses::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.course.view', AlsoAsks::builtIn('events.course.mine.view', Relationship::Audience), 'events.demand.view', AlsoAsks::builtIn('events.demand.mine.view', Relationship::CourseInstructor), 'events.courseInstructor.view'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    // The filters on demand, and another person as the instructor, are taken only from an admin who reads every course's.
    DeclareRefusals::using(RefusalCode::PermissionMissing, RefusalCode::SecondFactorNeeded),
]);
Route::post('/courses', [CreateCourse::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::AgeBandUnknown, RefusalCode::UnknownReference, RefusalCode::CertificationInUse, RefusalCode::CourseGrantsNothing),
    KeepIdempotency::class,
    // A course sent twice by a person's hand is made once (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// Anyone reads a course for everyone, a visitor too; a course for members is read by the people who can come to it.
Route::get('/courses/{courseId}', [ReadCourse::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.course.view', AlsoAsks::builtIn('events.course.mine.view', Relationship::Audience), 'events.course.edit'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    // A course for members is refused to a nonmember as outside its audience, and to a visitor as a missing permission.
    DeclareRefusals::using(RefusalCode::AudienceExcludes, RefusalCode::PermissionMissing),
]);
// A course's place in the list of courses, read as the list is: its search, filters and order, the filters on
// demand and another person as the instructor refused as the list refuses them (ADM-1, R526).
Route::get('/courses/{courseId}/neighbors', [ReadCourseNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'course', alsoFor: [Relationship::Audience]), AlsoAsks::using('events.demand.view', AlsoAsks::builtIn('events.demand.mine.view', Relationship::CourseInstructor), 'events.courseInstructor.view', 'events.course.mine.view'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AudienceExcludes),
]);
Route::patch('/courses/{courseId}', [ChangeCourse::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::AgeBandUnknown, RefusalCode::UnknownReference, RefusalCode::EventIncomplete, RefusalCode::CertificationInUse, RefusalCode::CourseGrantsNothing, RefusalCode::Unavailable),
    RequireIfMatch::of('courseId'),
]);
Route::delete('/courses/{courseId}', [RetireCourse::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('courseId'),
]);
// A course's description, and nothing else of it, by whoever manages courses and by a person on its list
// of instructors through the relationship alone while their second factor is live (EVT-11).
Route::patch('/courses/{courseId}/text', [ChangeCourseText::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'courseText', alsoFor: [Relationship::CourseInstructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('courseId'),
]);
// A course's one picture (EVT-1, EVT-38, SEC-17), which every class of it shows: set in place of the one it
// had, or removed, by whoever changes its text. A PUT, so no idempotency key: the same picture sent twice
// leaves one.
Route::put('/courses/{courseId}/picture', [SetCoursePicture::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'courseText', alsoFor: [Relationship::CourseInstructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::Unavailable),
    RequireIfMatch::of('courseId'),
]);
Route::delete('/courses/{courseId}/picture', [RemoveCoursePicture::class, '__invoke'])->middleware([
    CheckPermission::partOf('courseText', alsoFor: [Relationship::CourseInstructor]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('courseId'),
]);
// A course's picture, given to anyone while the course is not retired, a visitor too, since the list of courses
// shows a visitor every course by its name and its picture (POR-8); counted against the address as every public
// read of a file is.
Route::get('/courses/{courseId}/pictures/{coursePictureId}', [ReadCoursePicture::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('events.course.view', 'events.course.edit'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
// A course's instructors are the holders of its certification for teachers: adding one grants it, and
// taking one off revokes it, each asking in its own code what granting and revoking ask (CERT-11), declared
// beside: adding asks the grant, and defining the certification where the course names none yet. The
// list is read through a role alone, so a person who reads the course as one who can come to it is
// refused it as any permission is refused, and counted so.
Route::get('/courses/{courseId}/instructors', [ListCourseInstructors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'courseInstructor'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/courses/{courseId}/instructors', [AddCourseInstructor::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'courseInstructor'), AlsoAsks::using('certifications.certificationHolding.create', 'certifications.certification.create'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotGrantedByHand, RefusalCode::RequirementsNotMet, RefusalCode::RenewalMethodNotAllowed, RefusalCode::UnknownReference, RefusalCode::PermissionNotHeld, RefusalCode::OwnRecord, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
// An instructor marks themselves active or not active for a course they teach, while their second factor
// is live, and an admin who manages events marks anyone on the list (CERT-11): the relationship
// courseInstructor reaches the course, and own the person, so an instructor reaches no one else's row.
Route::patch('/courses/{courseId}/instructors/{personId}', [ChangeCourseInstructor::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'courseInstructor', alsoForEach: ['courseId' => Relationship::CourseInstructor, 'personId' => Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('courseInstructor'),
]);
Route::delete('/courses/{courseId}/instructors/{personId}', [RemoveCourseInstructor::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'courseInstructor', addressesPerson: []), AlsoAsks::using('certifications.certificationHolding.revoke'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
    AnswerStatus::using(204),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
// The roster types a course chooses among: which page its classes' instructors use for each class's people.
Route::get('/rosterTypes', [ListRosterTypes::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'course'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
