<?php

/*
 * The visitor's Classes page (App\Http\Controllers\Public\Classes\ShowClasses), open to anyone, in the
 * public layout: every course the organization teaches, grouped by category, with the courses looking for an
 * instructor at the end; and a course's own page (App\Http\Controllers\Public\Classes\ShowPublicCourse),
 * which the Classes page opens over itself, with the own page of each picture of its gallery Pictures from classes. A person signed in is sent on to their own Classes page, and to
 * the member's page of a course (routes/web/portalClasses.php). A course's picture for anyone is served at
 * its public address (routes/web/publicPictures.php).
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Classes\ShowClasses;
use App\Http\Controllers\Public\Classes\ShowPublicCourse;
use App\Http\Controllers\Public\Classes\ShowPublicCoursePicture;
use Illuminate\Support\Facades\Route;

Route::get('/classes', ShowClasses::class)->name('public.classes');
Route::get('/courses/{courseId}', ShowPublicCourse::class)->where('courseId', '[A-Za-z0-9]{22,64}')->name('public.classes.course');
Route::get('/classes/{courseId}/pictures/{classReviewPictureId}', ShowPublicCoursePicture::class)->where(['courseId' => '[A-Za-z0-9]{22,64}', 'classReviewPictureId' => '[A-Za-z0-9]{22,64}'])->name('public.classes.picture');
