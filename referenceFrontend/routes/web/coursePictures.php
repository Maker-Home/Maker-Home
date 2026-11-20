<?php

/*
 * A course's picture, which every class of it shows as its own, at two addresses, each read by the
 * signed-in person's own session (`readCoursePicture`). The first is the admin's, which the course's page,
 * its forms and a class's form draw (App\Http\Controllers\Admin\Courses\ShowCoursePicture). The second is
 * the member's side, which the page where a course's instructors change its description and picture draws
 * (App\Http\Controllers\Portal\Teaching\ShowCoursePicture). A class's page and the calendar draw a class's
 * picture at the class's own addresses (routes/web/eventPictures.php), which the server answers with its
 * course's. Both pass the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Courses\ShowCoursePicture;
use App\Http\Controllers\Portal\Teaching\ShowCoursePicture as ShowInstructorsCoursePicture;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$courseId = '[A-Za-z0-9]{22,64}';
$pictureId = '[A-Za-z0-9]{22}';

Route::get('/admin/courses/{courseId}/pictures/{coursePictureId}', ShowCoursePicture::class)->where(['courseId' => $courseId, 'coursePictureId' => $pictureId])
    ->middleware(RequireSignIn::ALIAS)->name('admin.courses.picture');

Route::get('/portal/teaching/courses/{courseId}/pictures/{coursePictureId}', ShowInstructorsCoursePicture::class)->where(['courseId' => $courseId, 'coursePictureId' => $pictureId])
    ->middleware(RequireSignIn::ALIAS)->name('portal.teaching.courses.picture');
