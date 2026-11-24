<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\ApiClient;
use App\ApiClient\InstructorApplication;
use App\ApiClient\InstructorApplicationStatus;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/classDemand/applications`: the Applications tab of Class demand (docs/design.md EVT-41,
 * listInstructorApplications): each open instructor application, paged by the API's cursor and narrowed
 * to one course where the query names it (`courseId`), each row its own anchor, so a queue's item leads
 * to it. Accept asks first in the confirm box; Decline asks the reason. Each sends the key its row drew,
 * so a second press decides it once; both are drawn disabled for a person who may not decide
 * applications.
 */
final readonly class ShowApplications
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  ClassDemandTabs  $tabs  The tabs the person may not open.
     * @param  ClassDemandLinks  $links  Where a course's or a class's name leads.
     * @param  IdempotencyKeys  $keys  The key each row's forms carry.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private ClassDemandTabs $tabs,
        private ClassDemandLinks $links,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the course and the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $unopened = $this->pages->unlessRoleGives(PermissionKey::EventsInstructorApplicationView, PermissionKey::EventsInstructorApplicationMineView, ClassDemandTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $courseId = FormInput::query($request, 'courseId');
        $cursor = FormInput::query($request, 'cursor');
        $listed = $this->api->listInstructorApplications(courseId: $courseId, status: InstructorApplicationStatus::Open, cursor: $cursor);
        if ($listed instanceof Refusal) {
            return $this->pages->refusedPage($listed, 'listInstructorApplications', ClassDemandTabs::TITLE);
        }
        $keys = [];
        foreach ($listed->items as $application) {
            $keys[$application->id] = [
                'accept' => $this->keys->forForm($request, AcceptApplication::form($application->id)),
                'decline' => $this->keys->forForm($request, DeclineApplication::form($application->id)),
            ];
        }

        return new Response($this->views->make('admin.classDemand.applications', [
            'listed' => $listed,
            'courseId' => $courseId,
            'keys' => $keys,
            'disabledTabs' => $this->tabs->disabled(),
            'mayDecide' => $this->access->holds(PermissionKey::EventsInstructorApplicationDecide),
            'courseLinks' => $this->links->courses(array_map(static fn (InstructorApplication $application): string => $application->course->id, $listed->items)),
        ])->render());
    }
}
