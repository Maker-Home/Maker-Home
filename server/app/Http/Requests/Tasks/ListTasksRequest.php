<?php

declare(strict_types=1);

namespace App\Http\Requests\Tasks;

use App\Enums\Tasks\TaskSort;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Services\Tasks\Tasks;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\PublicId;
use Illuminate\Validation\Rule;

/**
 * The input of listing a task list's tasks (docs/design.md QUE-2): only the tasks assigned to one person, or to
 * nobody, if wanted, the order, and the page.
 */
#[Describes('Only the tasks assigned to the person of this id, or `none` for the tasks assigned to nobody.', field: 'assigneeId')]
#[Describes('The field to sort on. A leading minus sorts from last to first. By since when, the oldest first, where left out.', field: 'sort')]
#[Filter('assigneeId', reads: 'assignee')]
final class ListTasksRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter and the order, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'assigneeId' => ['sometimes', 'string', 'regex:/^(?:'.Tasks::UNASSIGNED.'|[A-Za-z0-9]{'.PublicId::LENGTH.'})$/'],
            'sort' => ['sometimes', Rule::enum(TaskSort::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only the tasks assigned to the person of this id, or to nobody for `none`; null for every task.
     */
    public function assigneeId(): ?string
    {
        $value = $this->validated('assigneeId');

        return is_string($value) ? $value : null;
    }

    /**
     * The order asked for.
     */
    public function sort(): TaskSort
    {
        $sort = $this->validated('sort');

        return is_string($sort) ? TaskSort::from($sort) : TaskSort::Since;
    }
}
