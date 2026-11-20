<?php

/*
 * Edit the course, on the member's side: the page where a person on a course's list of instructors
 * changes its description and its picture (App\Http\Controllers\Portal\Teaching\ShowCourseText), opened
 * from a class's card and from Courses you teach on Teaching, and the press that saves it
 * (App\Http\Controllers\Portal\Teaching\ChangeCourseText), which lands where the page was opened from.
 * Both pass the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Teaching\ChangeCourseText;
use App\Http\Controllers\Portal\Teaching\ShowCourseText;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$courseId = '[A-Za-z0-9]{22,64}';

Route::get('/portal/teaching/courses/{courseId}/text', ShowCourseText::class)->where('courseId', $courseId)
    ->middleware(RequireSignIn::ALIAS)->name('portal.teaching.courses.text');

Route::patch('/portal/teaching/courses/{courseId}/text', ChangeCourseText::class)->where('courseId', $courseId)
    ->middleware(RequireSignIn::ALIAS)->name('portal.teaching.courses.text.change');
