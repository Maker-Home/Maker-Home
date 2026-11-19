<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\InstructorEarning;
use App\ApiClient\InstructorEarningStatus;
use App\ApiClient\InstructorEarningType;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/instructorPay`: the Waiting tab of the treasurer's page of instructor pay (docs/design.md
 * INS-4, INS-5, listInstructorEarnings): the lines that wait for approval, a page at a time by the API's
 * cursor, the oldest first, grouped under each class in the order its first line comes. A correction
 * names the line it corrects where that line is on the page or, where it is not, among the lines of its
 * class, which are read once for each such class; where that read is refused, it says Correction alone.
 * Approve and Change amount are drawn for a person who
 * may manage instructor pay, and disabled for one who may not.
 */
final readonly class ShowWaitingEarnings
{
    /** The most lines of one class read to name the lines its corrections correct. */
    private const int CLASS_LINES = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  InstructorPayTabs  $tabs  The tabs the person may not open.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private InstructorPayTabs $tabs,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $unopened = $this->pages->unlessRoleGives(PermissionKey::MoneyInstructorPayView, InstructorPayTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $cursor = FormInput::query($request, 'cursor');
        $listed = $this->api->listInstructorEarnings(status: InstructorEarningStatus::Waiting, cursor: $cursor);
        if ($listed instanceof Refusal) {
            return $this->pages->refusedPage($listed, 'listInstructorEarnings', InstructorPayTabs::TITLE);
        }
        $groups = [];
        $read = [];
        foreach ($listed->items as $line) {
            $groups[$line->event->id] ??= ['event' => $line->event, 'lines' => []];
            $groups[$line->event->id]['lines'][] = $line;
            $read[$line->id] = $line;
        }

        return new Response($this->views->make('admin.instructorPay.waiting', [
            'listed' => $listed,
            'cursor' => $cursor,
            'groups' => array_values($groups),
            'read' => $this->withCorrected($listed->items, $read),
            'disabledTabs' => $this->tabs->disabled(),
            'mayManage' => $this->access->holds(PermissionKey::MoneyInstructorPayManage),
        ])->render());
    }

    /**
     * The lines read, with those of each class whose corrections correct a line not on the page.
     *
     * @param  list<InstructorEarning>  $lines  The page's lines.
     * @param  array<string, InstructorEarning>  $read  The page's lines, by id.
     * @return array<string, InstructorEarning>
     */
    private function withCorrected(array $lines, array $read): array
    {
        $classes = [];
        foreach ($lines as $line) {
            if ($line->type === InstructorEarningType::Correction && $line->corrects !== null && ! isset($read[$line->corrects])) {
                $classes[$line->event->id] = true;
            }
        }
        foreach (array_keys($classes) as $eventId) {
            $ofClass = $this->api->listInstructorEarnings(eventId: (string) $eventId, limit: self::CLASS_LINES);
            if ($ofClass instanceof Refusal) {
                continue;
            }
            foreach ($ofClass->items as $line) {
                $read[$line->id] ??= $line;
            }
        }

        return $read;
    }
}
