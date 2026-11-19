<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/instructorPay/questions`: the Questions tab of the treasurer's page of instructor pay
 * (docs/design.md INS-7, listInstructorEarnings with `questioned`): each line whose instructor's question
 * waits for an answer, the latest question first as the server orders them, a page at a time by the API's
 * cursor, with the instructor, the class, the amount, the status, the question and when it was asked.
 * Answer opens its form in a modal ({@see ShowAnswerQuestion}); it is drawn for a person who may manage
 * instructor pay, and disabled for one who may not.
 */
final readonly class ShowQuestionedEarnings
{
    /** The part of the list, which Answer and the pager redraw. */
    public const string LIST = 'questionsList';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  InstructorPayTabs  $tabs  The tabs the person may not open.
     * @param  OrganizationTime  $time  When each question was asked, as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private InstructorPayTabs $tabs,
        private OrganizationTime $time,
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
        $listed = $this->api->listInstructorEarnings(questioned: true, cursor: $cursor);
        if ($listed instanceof Refusal) {
            return $this->pages->refusedPage($listed, 'listInstructorEarnings', InstructorPayTabs::TITLE);
        }

        return new Response($this->views->make('admin.instructorPay.questions', [
            'listed' => $listed,
            'cursor' => $cursor,
            'time' => $this->time,
            'disabledTabs' => $this->tabs->disabled(),
            'mayManage' => $this->access->holds(PermissionKey::MoneyInstructorPayManage),
        ])->render());
    }
}
