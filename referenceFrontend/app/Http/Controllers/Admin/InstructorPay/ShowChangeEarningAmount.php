<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\InstructorEarning;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/instructorPay/classes/{eventId}/earnings/{instructorEarningId}/amount`: Change amount, from
 * a row of the Waiting tab (docs/design.md INS-5, correctInstructorEarning): the figure the instructor is
 * to have for the class in all, never below nothing, with the treasurer's reason, offered to a person who
 * may manage instructor pay. It reads the class's lines once, finds the row's line among them, and shows
 * the instructor's lines of the class as the server answers them, each with its amount and status; it
 * adds nothing up, and the amount is left empty. It keeps the page of the tab it was opened from
 * (`cursor`), so Save goes back to it. A modal shows it; it is a page of its own with script off.
 */
final readonly class ShowChangeEarningAmount
{
    /** The form's name on its page. */
    public const string FORM = 'changeAmount';

    /** The most lines of one class read. */
    private const int CLASS_LINES = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private IdempotencyKeys $keys,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $eventId  The class, from the path.
     * @param  string  $instructorEarningId  The line, from the path.
     *
     * @throws NotFoundHttpException For a line the class does not have.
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
        if ($line === null) {
            throw new NotFoundHttpException;
        }
        $read = [];
        foreach ($ofClass->items as $other) {
            $read[$other->id] = $other;
        }

        return new Response($this->views->make('admin.instructorPay.changeAmount', [
            'line' => $line,
            'theirs' => array_values(array_filter($ofClass->items, static fn (InstructorEarning $other): bool => $other->instructor->id === $line->instructor->id)),
            'read' => $read,
            'more' => $ofClass->nextCursor !== null,
            'cursor' => InstructorPayTabs::cursorOf($request),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
