<?php

/*
 * The operations of the feedback tag (docs/design.md ADM-19): a signed-in person sending a feedback report
 * with the Feedback button, and the admins who read reports listing them, reading one with its screenshot,
 * recording and place in the list, closing one as done or declined, reopening one and deleting one. Loaded
 * under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Enums\Permissions\BuiltInHolder;
use App\Http\Controllers\Api\Feedback\CloseFeedbackReport;
use App\Http\Controllers\Api\Feedback\DeleteFeedbackReport;
use App\Http\Controllers\Api\Feedback\ListFeedbackReports;
use App\Http\Controllers\Api\Feedback\ReadFeedbackReport;
use App\Http\Controllers\Api\Feedback\ReadFeedbackReportNeighbors;
use App\Http\Controllers\Api\Feedback\ReadFeedbackReportScreenshot;
use App\Http\Controllers\Api\Feedback\ReadFeedbackReportVideo;
use App\Http\Controllers\Api\Feedback\ReopenFeedbackReport;
use App\Http\Controllers\Api\Feedback\SendFeedbackReport;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// Any signed-in person sends one, a number stored an hour; the id the page gave a report is stored once for
// each sender, so a report sent again stores nothing and answers the one stored.
Route::post('/feedbackReports', [SendFeedbackReport::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [BuiltInHolder::SignedIn], ownRecords: true),
    RateLimit::using(RateLimitClass::FeedbackReport),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ReportVersionUnsupported, RefusalCode::AttachmentTooLarge, RefusalCode::AttachmentRefused),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/feedbackReports', [ListFeedbackReports::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/feedbackReports/{feedbackReportId}', [ReadFeedbackReport::class, '__invoke'])->middleware([
    CheckPermission::byPath(namingPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A report's place in the list of feedback reports, read as the list is, under its permission, with its filters (ADM-1).
Route::get('/feedbackReports/{feedbackReportId}/neighbors', [ReadFeedbackReportNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'feedbackReport', namingPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/feedbackReports/{feedbackReportId}/screenshot', [ReadFeedbackReportScreenshot::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'feedbackReport', namingPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/feedbackReports/{feedbackReportId}/video', [ReadFeedbackReportVideo::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'feedbackReport', namingPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Closing names who closes it, a key's close the key; one closed the same way already answers as it stands.
Route::post('/feedbackReports/{feedbackReportId}/close', [CloseFeedbackReport::class, '__invoke'])->middleware([
    CheckPermission::byPath(namingPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ReportClosed),
    KeepIdempotency::class,
    RequireIfMatch::of('feedbackReportId'),
]);
Route::post('/feedbackReports/{feedbackReportId}/reopen', [ReopenFeedbackReport::class, '__invoke'])->middleware([
    CheckPermission::byPath(namingPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
    RequireIfMatch::of('feedbackReportId'),
]);
Route::delete('/feedbackReports/{feedbackReportId}', [DeleteFeedbackReport::class, '__invoke'])->middleware([
    CheckPermission::byPath(namingPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('feedbackReportId'),
]);
