<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing every event (docs/design.md ADM-1, API-5): words to search for in the name, the
 * filters, each optional, and the page,
 * as {@see ManagedEventListFields} reads them.
 */
#[Describes('Words to find in the event\'s name, case ignored. An event is listed where every word is found.', field: 'search')]
#[Describes('Only events in this state.', field: 'state')]
#[Describes('Only events for this audience.', field: 'audience')]
#[Describes('Only events with a meeting that starts on this day or later, where the organization is.', field: 'from')]
#[Describes('Only events with a meeting that starts on this day or earlier, where the organization is; not before from.', field: 'until', checkedBeyondRules: true)]
#[Describes(DayRange::DESCRIPTION, field: 'datePreset', checkedBeyondRules: true)]
#[Describes('Only events that name this category.', field: 'categoryId')]
#[Describes('Only classes of this course.', field: 'courseId')]
#[Describes('Only events held in this area.', field: 'areaId')]
#[Describes('`true` for only the classes that need a teacher: coming, of a course, and with no instructor; `false` for only the events that do not. Left out for both.', field: 'needsTeacher')]
#[Describes('Only the events of the run whose first event this is, that event included.', field: 'firstOfRunId')]
#[Filter('search', reads: 'event')]
#[Filter('state')]
#[Filter('audience', reads: 'event')]
#[Filter('from', reads: 'event')]
#[Filter('until', reads: 'event')]
#[Filter('datePreset', reads: 'event')]
#[Filter('categoryId', reads: 'event')]
#[Filter('courseId', reads: 'event')]
#[Filter('areaId', reads: 'event')]
#[Filter('needsTeacher', reads: 'event')]
#[Filter('firstOfRunId')]
#[DayRange(from: 'from', to: 'until', preset: 'datePreset', moments: false)]
final class ListManagedEventsRequest extends ApiRequest
{
    use ManagedEventListFields;
    use PagedRequest;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->listRules(), ...$this->pageRules()];
    }
}
