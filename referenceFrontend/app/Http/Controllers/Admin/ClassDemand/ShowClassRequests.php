<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\ApiClient;
use App\ApiClient\ClassRequest;
use App\ApiClient\ClassRequestStatus;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/classDemand/requests` and `GET /admin/classDemand/suggestions`: the Requests and the
 * Suggestions tabs of Class demand (docs/design.md EVT-17, listClassRequests): the open asks for a
 * course, or the open suggestions of a class no course is, paged by the API's cursor, the requests
 * narrowed to one course where the query names it (`courseId`, from a course's page). Each has Close,
 * which asks the reason; a suggestion also has Set course. Both are drawn disabled for a person who may
 * not manage the requests.
 */
final readonly class ShowClassRequests
{
    /** The Suggestions tab's route; the other is the Requests tab. */
    public const string SUGGESTIONS = 'admin.classDemand.suggestions';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  ClassDemandTabs  $tabs  The tabs the person may not open.
     * @param  ClassDemandLinks  $links  Where a course's or a class's name leads.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private ClassDemandTabs $tabs,
        private ClassDemandLinks $links,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the course and the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $unopened = $this->pages->unlessRoleGives(PermissionKey::EventsClassRequestView, ClassDemandTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $suggestions = $request->routeIs(self::SUGGESTIONS);
        $courseId = $suggestions ? null : FormInput::query($request, 'courseId');
        $cursor = FormInput::query($request, 'cursor');
        $listed = $this->api->listClassRequests(courseId: $courseId, status: ClassRequestStatus::Open, suggestion: $suggestions, cursor: $cursor);
        if ($listed instanceof Refusal) {
            return $this->pages->refusedPage($listed, 'listClassRequests', ClassDemandTabs::TITLE);
        }

        return new Response($this->views->make($suggestions ? 'admin.classDemand.suggestions' : 'admin.classDemand.requests', [
            'listed' => $listed,
            'courseId' => $courseId,
            'disabledTabs' => $this->tabs->disabled(),
            'mayManage' => $this->access->holds(PermissionKey::EventsClassRequestManage),
            'courseLinks' => $this->links->courses(array_map(static fn (ClassRequest $asked): ?string => $asked->course?->id, $listed->items)),
        ])->render());
    }
}
