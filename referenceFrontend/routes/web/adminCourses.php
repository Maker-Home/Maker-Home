<?php

/*
 * The admin screens for courses (docs/design.md EVT-1, EVT-5, AGE-4): the courses listed; a course made,
 * read, changed and retired; its lines for the age bands saved together; and its instructors added, found,
 * marked active or not and taken off; and the documents it carries chosen. The new course's form and
 * the form that changes one are pages of their own, which the list and the course's page open in a
 * modal. App\Providers\CoursesAdminServiceProvider adds the menu entry. Each page opens only for a person
 * whose role reads every course, since the API also answers a course to the people who can come to it.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Courses\AddCourseInstructor;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Http\Controllers\Admin\Courses\ChangeCourseDocuments;
use App\Http\Controllers\Admin\Courses\ChangeCourseInstructor;
use App\Http\Controllers\Admin\Courses\CreateCourse;
use App\Http\Controllers\Admin\Courses\FindCourseInstructor;
use App\Http\Controllers\Admin\Courses\ListCourses;
use App\Http\Controllers\Admin\Courses\RemoveCourseInstructor;
use App\Http\Controllers\Admin\Courses\RetireCourse;
use App\Http\Controllers\Admin\Courses\ShowCourse;
use App\Http\Controllers\Admin\Courses\ShowCourseDocuments;
use App\Http\Controllers\Admin\Courses\ShowCreateCourse;
use App\Http\Controllers\Admin\Courses\ShowEditCourse;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/courses')->middleware(RequireSignIn::ALIAS)->name('admin.courses.')->group(function () use ($id): void {
    Route::get('/', ListCourses::class)->name('index');
    Route::get('/new', ShowCreateCourse::class)->name('create');
    Route::post('/', CreateCourse::class)->name('store');
    Route::get('/{courseId}', ShowCourse::class)->where('courseId', $id)->name('show');
    Route::get('/{courseId}/edit', ShowEditCourse::class)->where('courseId', $id)->name('edit');
    Route::patch('/{courseId}', ChangeCourse::class)->where('courseId', $id)->name('change');
    Route::delete('/{courseId}', RetireCourse::class)->where('courseId', $id)->name('retire');
    Route::get('/{courseId}/instructors/new', FindCourseInstructor::class)->where('courseId', $id)->name('instructors.find');
    Route::put('/{courseId}/instructors/{personId}', AddCourseInstructor::class)->where(['courseId' => $id, 'personId' => $id])->name('instructors.add');
    Route::patch('/{courseId}/instructors/{personId}', ChangeCourseInstructor::class)->where(['courseId' => $id, 'personId' => $id])->name('instructors.change');
    Route::delete('/{courseId}/instructors/{personId}', RemoveCourseInstructor::class)->where(['courseId' => $id, 'personId' => $id])->name('instructors.remove');
    Route::get('/{courseId}/documents', ShowCourseDocuments::class)->where('courseId', $id)->name('documents');
    Route::put('/{courseId}/documents', ChangeCourseDocuments::class)->where('courseId', $id)->name('documents.change');
});
