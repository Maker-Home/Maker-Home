<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of an event's place in the admins' list of every event (docs/design.md ADM-1, R526): the list's
 * own filters, each optional, as {@see ManagedEventListFields} reads them, and no page.
 */
#[Describes('Only events in this state.', field: 'state')]
#[Describes('Only events for this audience.', field: 'audience')]
#[Describes('Only events with a meeting that starts on this day or later, where the organization is.', field: 'from')]
#[Describes('Only events with a meeting that starts on this day or earlier, where the organization is; not before from.', field: 'until', checkedBeyondRules: true)]
#[Describes('Only events that name this category.', field: 'categoryId')]
#[Describes('Only classes of this course.', field: 'courseId')]
#[Describes('Only events held in this area.', field: 'areaId')]
#[Describes('`true` for only the classes that need a teacher: coming, of a course, and with no instructor; `false` for only the events that do not. Left out for both.', field: 'needsTeacher')]
final class ReadManagedEventNeighborsRequest extends ApiRequest
{
    use ManagedEventListFields;

    /**
     * The list's filters.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
