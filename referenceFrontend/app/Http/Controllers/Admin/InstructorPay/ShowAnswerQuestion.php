<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\InstructorEarning;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/instructorPay/classes/{eventId}/earnings/{instructorEarningId}/answer`: Answer, from a row
 * of the Questions tab (docs/design.md INS-7, answerInstructorEarningQuestion), offered to a person who may
 * manage instructor pay: "Answer {name}", the line's class, amount and status, the instructor's question
 * and when it was asked, then Answer and Send ({@see AnswerQuestion}). It reads the class's lines once and
 * finds the row's line among them. A line whose question is answered already, opened by its address, is
 * drawn with its answer and no form. It keeps the page of the tab it was opened from (`cursor`), so Send
 * goes back to it. A modal shows it; it is a page of its own with script off.
 */
final readonly class ShowAnswerQuestion
{
    /** The form's name on its page. */
    public const string FORM = 'answerQuestion';

    /** The most lines of one class read. */
    private const int CLASS_LINES = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  OrganizationTime  $time  When the question was asked, as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private OrganizationTime $time,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $eventId  The class, from the path.
     * @param  string  $instructorEarningId  The line, from the path.
     *
     * @throws NotFoundHttpException For a line the class does not have, or one never questioned.
     */
    public function __invoke(Request $request, string $eventId, string $instructorEarningId): Response
    {
        $unopened = $this->pages->unlessRoleGives(PermissionKey::MoneyInstructorPayManage, InstructorPayTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $ofClass = $this->api->listInstructorEarnings(eventId: $eventId, limit: self::CLASS_LINES);
        if ($ofClass instanceof Refusal) {
            return $this->pages->refusedPage($ofClass, 'listInstructorEarnings', InstructorPayTabs::TITLE);
        }
        $line = array_find($ofClass->items, static fn (InstructorEarning $line): bool => $line->id === $instructorEarningId);
        if ($line === null || $line->question === null) {
            throw new NotFoundHttpException;
        }

        return new Response($this->views->make('admin.instructorPay.answer', [
            'line' => $line,
            'question' => $line->question,
            'time' => $this->time,
            'cursor' => InstructorPayTabs::cursorOf($request),
        ])->render());
    }
}
