<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\InstructorPay\InstructorEarningList;
use App\Models\People\Person;
use App\Services\InstructorPay\InstructorEarningAnswers;
use App\Services\InstructorPay\InstructorEarningReader;
use App\Support\Refusal;

/**
 * List what one instructor earned (docs/design.md INS-4, INS-5): each of their lines, the oldest first,
 * with what it was worked from and whether it waits for approval. A person reads their own; a role that
 * sees money reads anyone's. Another instructor of the same class reads none of them: a person the caller
 * may not be given is answered not found, as an id that names nobody (R129).
 */
final readonly class ListPersonInstructorEarnings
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
     * One page of the person's lines.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return InstructorEarningList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): InstructorEarningList|Refusal
    {
        $page = $this->reader->page($personId->public_id, null, null, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new InstructorEarningList($this->answers->of($page->items), $page->nextCursor);
    }
}
