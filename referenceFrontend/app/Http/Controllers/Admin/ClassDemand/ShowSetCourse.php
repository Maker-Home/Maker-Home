<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\Events\EventChoices;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/classDemand/suggestions/{classRequestId}/course`: Set course, the form that puts an open
 * suggestion under a course, so that it counts as an ask for that course (docs/design.md EVT-17,
 * changeClassRequest): the suggestion's name, Course with the courses to choose from, Area with No area and
 * the areas that are not retired (`listEventAreas`), the suggestion's own chosen, and Set course. It is a
 * form's own page, which the Suggestions tab opens in a modal; it opens only for a person whose role
 * manages the requests.
 */
final readonly class ShowSetCourse
{
    /** The page's title. */
    public const string TITLE = 'Set course';

    /**
     * @param  OpenRecords  $records  Finds the suggestion.
     * @param  EventChoices  $choices  The courses to choose from.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private OpenRecords $records,
        private EventChoices $choices,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $classRequestId  The suggestion, from the path.
     *
     * @throws NotFoundHttpException Where no open suggestion has that id.
     */
    public function __invoke(string $classRequestId): Response
    {
        $unopened = $this->pages->unlessRoleGrants('changeClassRequest', self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $suggestion = $this->records->suggestion($classRequestId);
        if ($suggestion instanceof Refusal) {
            return $this->pages->refusedPage($suggestion, 'listClassRequests', self::TITLE);
        }
        if ($suggestion === null) {
            throw new NotFoundHttpException;
        }

        return new Response($this->views->make('admin.classDemand.setCourse', [
            'suggestion' => $suggestion,
            'courses' => $this->choices->courses(),
            'areas' => $this->choices->areas(),
        ])->render());
    }
}
