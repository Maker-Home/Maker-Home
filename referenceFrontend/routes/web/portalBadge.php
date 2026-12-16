<?php

/*
 * The member's badge on the phone (docs/design.md section 10.3, ACC-5, ACC-26, ACC-28, POR-3, POR-4,
 * POR-5): the badge page, generic, which the service worker keeps; the frontend's time, which the page
 * corrects the phone's clock by; and, behind the sign-in door, enrolling this phone, whether one of the
 * person's phones is still enrolled, and revoking one from the security page. The page and the time open
 * no session, as the shell's routes do (routes/web/portalShell.php): the worker fetches the page with no
 * cookie, and the page asks the time at moments a person does not choose.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Badge\EnrollPhone;
use App\Http\Controllers\Portal\Badge\RevokeEnrollment;
use App\Http\Controllers\Portal\Badge\ShowBadge;
use App\Http\Controllers\Portal\Badge\ShowEnrollment;
use App\Http\Controllers\Portal\Badge\ShowTime;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

$id = Ids::PATTERN;

Route::prefix('portal')->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class])->group(function (): void {
    Route::get('/badge', ShowBadge::class)->name('portal.badge');
    Route::get('/badge/time', ShowTime::class)->name('portal.badge.time');
});

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->group(function () use ($id): void {
    Route::post('/badge/enrollments', EnrollPhone::class)->name('portal.badge.enroll');
    Route::get('/badge/enrollments/{badgeEnrollmentId}', ShowEnrollment::class)->where('badgeEnrollmentId', $id)->name('portal.badge.enrollment');
    Route::delete('/security/badge-enrollments/{badgeEnrollmentId}', RevokeEnrollment::class)->where('badgeEnrollmentId', $id)->name('portal.security.revokeBadgeEnrollment');
});
