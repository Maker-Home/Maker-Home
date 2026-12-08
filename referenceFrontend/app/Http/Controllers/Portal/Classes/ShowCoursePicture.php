<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\Course;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Classes\CourseGallery;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A picture of the gallery Pictures from classes on a course's page in the portal (docs/design.md POR-8,
 * EVT-47), its own page, which the gallery opens in the modal: the picture large and the class it was taken at.
 */
final readonly class ShowCoursePicture
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads.
     * @param  OrganizationTime  $organization  The time zone a day is shown in.
     * @param  UrlGenerator  $urls  The course's page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $courseId  The course's id, from the path.
     * @param  string  $classReviewPictureId  The picture's id, from the path.
     *
     * @throws NotFoundHttpException Where the course cannot be read whole or does not show the picture.
     */
    public function __invoke(string $courseId, string $classReviewPictureId): Response
    {
        $this->access->token();
        $course = $this->pool->readCourse($courseId)->answer();
        $picture = $course instanceof Course ? CourseGallery::find($course, $classReviewPictureId) : null;
        if (! $course instanceof Course || $picture === null) {
            throw new NotFoundHttpException;
        }

        return new Response($this->views->make('classes.picture', [
            'layout' => 'portal',
            'title' => CourseGallery::TITLE,
            'picture' => $picture,
            'public' => false,
            'caption' => CourseGallery::caption($picture, $this->organization->zone()),
            'back' => $this->urls->route('portal.classes.course', ['courseId' => $courseId]),
        ])->render());
    }
}
