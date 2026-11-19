<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\ListInstructorEarningsRequest;
use App\Http\Resources\InstructorPay\InstructorEarningList;
use App\Services\InstructorPay\InstructorEarningAnswers;
use App\Services\InstructorPay\InstructorEarningReader;
use App\Support\Refusal;

/**
 * List what instructors earned (docs/design.md INS-4, INS-5): every line, the oldest first, with what it
 * was worked from and whether it waits for approval, for one instructor, one class or one status where
 * asked; and the lines whose instructor's question waits for an answer, the latest question first, for
 * the treasurer's tab of questions (INS-7). The treasurer's page of instructor pay reads it, and the
 * queue's item opens it. Given to a role that sees money; a person reads their own through their own list.
 */
final readonly class ListInstructorEarnings
{
    /**
     * @param  InstructorEarningReader  $reader  The lines.
     * @param  InstructorEarningAnswers  $answers  The answer for each.
     */
    public function __construct(
        private InstructorEarningReader $reader,
        private InstructorEarningAnswers $answers,
    ) {}

    /**
     * One page of the lines.
     *
     * @param  ListInstructorEarningsRequest  $request  The filters and the page.
     * @return InstructorEarningList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListInstructorEarningsRequest $request): InstructorEarningList|Refusal
    {
        $page = $this->reader->page($request->personId(), $request->eventId(), $request->status(), $request->page(), $request->questioned());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new InstructorEarningList($this->answers->of($page->items), $page->nextCursor);
    }
}
