<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\ListPersonTaughtEventsRequest;
use App\Http\Resources\InstructorPay\TaughtEventList;
use App\Models\People\Person;
use App\Services\InstructorPay\PersonInstructorPayReader;
use App\Services\InstructorPay\TaughtEventReader;
use App\Support\Refusal;

/**
 * List the classes one instructor taught (docs/design.md INS-1, INS-2, INS-7): each class whose attendance
 * was submitted in a calendar year, this year by default, and which kept them among its instructors, paid
 * or not, the latest first, with its scheduled times, their own times for a class paid by the hours taught and no
 * other instructor's, and what their lines for it come to. These are pay details: a person reads their own,
 * and a role that sees money reads anyone's. A person the caller may not be given is refused exactly as an
 * id that names nobody is refused them (SEC-10, R129).
 */
final readonly class ListPersonTaughtEvents
{
    /**
     * @param  TaughtEventReader  $reader  The classes.
     * @param  PersonInstructorPayReader  $pay  This year.
     */
    public function __construct(
        private TaughtEventReader $reader,
        private PersonInstructorPayReader $pay,
    ) {}

    /**
     * One page of the classes.
     *
     * @param  ListPersonTaughtEventsRequest  $request  The year and the page.
     * @param  Person  $personId  The person the path named.
     * @return TaughtEventList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListPersonTaughtEventsRequest $request, Person $personId): TaughtEventList|Refusal
    {
        $page = $this->reader->page($personId, $request->year() ?? $this->pay->thisYear(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new TaughtEventList($this->reader->getResources($personId, $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
