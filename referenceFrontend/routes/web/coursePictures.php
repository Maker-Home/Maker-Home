<?php

/*
 * A course's picture, which every class of it shows as its own, at three addresses (`readCoursePicture`).
 * The first is the one the visitor's Classes page and a course's page draw (POR-8): it is fetched by people
 * who are not signed in, so it stands outside the steps of the web group, starts and reads no session, sets
 * no cookie, and reads the picture as nobody (App\Http\Controllers\Public\Classes\ShowCoursePicture). The
 * other two are each read by the signed-in person's own session. The second is the admin's, which the course's page,
 * its forms and a class's form draw (App\Http\Controllers\Admin\Courses\ShowCoursePicture). The third is
 * the member's side, which the page where a course's instructors change its description and picture draws
 * (App\Http\Controllers\Portal\Teaching\ShowCoursePicture). A class's page and the calendar draw a class's
 * picture at the class's own addresses (routes/web/eventPictures.php), which the server answers with its
 * course's. The admin's and the member's pass the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Courses\ShowCoursePicture;
use App\Http\Controllers\Portal\Teaching\ShowCoursePicture as ShowInstructorsCoursePicture;
use App\Http\Controllers\Public\Classes\ShowCoursePicture as ShowPublicCoursePicture;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$courseId = '[A-Za-z0-9]{22,64}';
$pictureId = '[A-Za-z0-9]{22}';

Route::get('/courses/{courseId}/pictures/{coursePictureId}', ShowPublicCoursePicture::class)->where(['courseId' => $courseId, 'coursePictureId' => $pictureId])
    ->withoutMiddleware('web')->name('courses.picture');

Route::get('/admin/courses/{courseId}/pictures/{coursePictureId}', ShowCoursePicture::class)->where(['courseId' => $courseId, 'coursePictureId' => $pictureId])
    ->middleware(RequireSignIn::ALIAS)->name('admin.courses.picture');

Route::get('/portal/teaching/courses/{courseId}/pictures/{coursePictureId}', ShowInstructorsCoursePicture::class)->where(['courseId' => $courseId, 'coursePictureId' => $pictureId])
    ->middleware(RequireSignIn::ALIAS)->name('portal.teaching.courses.picture');
