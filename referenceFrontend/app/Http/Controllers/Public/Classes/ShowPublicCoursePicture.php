<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\Course;
use App\Services\Admin\OrganizationTime;
use App\Services\SignIn\SignedInSession;
use App\Support\Classes\CourseGallery;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A picture of the gallery Pictures from classes on a course's page for a visitor (docs/design.md POR-8,
 * EVT-47), its own page in the public layout, which the gallery opens in the modal: the picture large and the
 * class it was taken at. A person signed in is sent on to the member's page of the picture.
 */
final readonly class ShowPublicCoursePicture
{
    /**
     * @param  ApiPool  $pool  The request's reads.
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  UrlGenerator  $urls  The course's page.
     * @param  OrganizationTime  $organization  The time zone a day is shown in.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private SignedInSession $session,
        private UrlGenerator $urls,
        private OrganizationTime $organization,
    ) {}

    /**
     * The page, or the member's page of the picture for a person signed in.
     *
     * @param  string  $courseId  The course's id, from the path.
     * @param  string  $classReviewPictureId  The picture's id, from the path.
     *
     * @throws NotFoundHttpException Where the course cannot be read whole or does not show the picture.
     */
    public function __invoke(string $courseId, string $classReviewPictureId): Response|RedirectResponse
    {
        if ($this->session->isSignedIn()) {
            return new RedirectResponse($this->urls->route('portal.classes.picture', ['courseId' => $courseId, 'classReviewPictureId' => $classReviewPictureId], false), 303);
        }
        $course = $this->pool->readCourse($courseId)->answer();
        $picture = $course instanceof Course ? CourseGallery::find($course, $classReviewPictureId) : null;
        if (! $course instanceof Course || $picture === null) {
            throw new NotFoundHttpException;
        }

        return new Response($this->views->make('classes.picture', [
            'layout' => 'public',
            'title' => CourseGallery::TITLE,
            'picture' => $picture,
            'public' => true,
            'caption' => CourseGallery::caption($picture, $this->organization->zone()),
            'back' => $this->urls->route('public.classes.course', ['courseId' => $courseId]),
        ])->render(), 200, ['Cache-Control' => 'max-age=60, private']);
    }
}
