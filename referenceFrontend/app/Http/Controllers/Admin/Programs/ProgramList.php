<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\PermissionKey;
use App\ApiClient\ProgramList as Programs;
use App\ApiClient\ProgramSort;
use App\ApiClient\ProgramType;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListOrder;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of programs as it declares itself (ADM-1, EVT-1), read a page at a time, with a program's
 * neighbors in it, with the query as the list's reader kept it.
 *
 * The filters of demand and the instructor carry the permission the contract names for their fields; the
 * API takes the caller's own person as the instructor from anyone, and another person only from a caller
 * who sees the instructors of every program. Its orders every reader may ask for. A program's page opened
 * from it steps through it. Its report takes its search, its filters and its order by the same names, so
 * its Views menu holds the person's own saved views and those others share; a saved view that holds a
 * filter the person may not use is refused by the API, and the page draws the refusal above the bar.
 */
final readonly class ProgramList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.programs.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listPrograms';

    /** The filter of a program's type, Class or Event, which the list shows from the start (EVT-1). */
    public const string TYPE = 'type';

    /** The report of this list, which takes its search, its filters and its order by the same names. */
    public const string REPORT = 'programList';

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a record's neighbors.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration.
     */
    public static function declaration(): ListDeclaration
    {
        $demand = PermissionKey::EventsDemandView;

        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            neighbors: self::class,
            report: self::REPORT,
            search: ListFilter::text('search', 'Name'),
            filters: [
                ListFilter::choice(self::TYPE, 'Type', [ProgramType::ClassValue->value => 'Classes', ProgramType::Event->value => 'Events'])->shownFromStart(),
                ListFilter::yesOrNo('scheduled', 'Scheduled')->shownFromStart(),
                ListFilter::yesOrNo('needsTeacher', 'Needs a teacher', $demand)->shownFromStart(),
                ListFilter::yesOrNo('unmetDemand', 'Unmet demand', $demand),
                ListFilter::yesOrNo('needsMoreInstructors', 'Needs more instructors'),
                ListFilter::person('instructorId', 'Instructor', 'listProgramInstructors'),
                ListFilter::retired(),
            ],
            views: [
                new BuiltInView('Classes', [self::TYPE => ProgramType::ClassValue->value]),
                new BuiltInView('Events', [self::TYPE => ProgramType::Event->value]),
                BuiltInView::retired(),
            ],
            orders: [
                new ListOrder(ProgramSort::Name->value, 'Name, A to Z'),
                new ListOrder(ProgramSort::MinusName->value, 'Name, Z to A'),
                new ListOrder(ProgramSort::LastSession->value, 'Last offered, oldest first'),
                new ListOrder(ProgramSort::MinusLastSession->value, 'Last offered, newest first'),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Programs|Refusal
    {
        return $this->pool->listPrograms(
            type: ProgramType::tryFrom($query->get(self::TYPE) ?? ''),
            search: $query->get('search'),
            scheduled: $query->bool('scheduled'),
            needsTeacher: $query->bool('needsTeacher'),
            unmetDemand: $query->bool('unmetDemand'),
            needsMoreInstructors: $query->bool('needsMoreInstructors'),
            instructorId: $query->get('instructorId'),
            retired: $query->bool(ListFilter::RETIRED),
            sort: ProgramSort::tryFrom($query->get(ListDeclaration::SORT) ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }

    /**
     * Ask for a program's neighbors in the list, with the same search, filters and order, and no page.
     *
     * @param  string  $recordId  The program's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readProgramNeighbors(
            $recordId,
            type: ProgramType::tryFrom($query->get(self::TYPE) ?? ''),
            search: $query->get('search'),
            scheduled: $query->bool('scheduled'),
            needsTeacher: $query->bool('needsTeacher'),
            unmetDemand: $query->bool('unmetDemand'),
            needsMoreInstructors: $query->bool('needsMoreInstructors'),
            instructorId: $query->get('instructorId'),
            retired: $query->bool(ListFilter::RETIRED),
            sort: ProgramSort::tryFrom($query->get(ListDeclaration::SORT) ?? ''),
        );
    }
}
