<?php

declare(strict_types=1);

namespace App\Http\Requests\Queues;

use App\Enums\Queues\QueueItemSort;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Services\Queues\QueueItems;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing a queue's items (docs/design.md QUE-2): only the items assigned to one person, or to
 * nobody, if wanted, the order, and the page.
 */
#[Describes('Only the items assigned to the person of this id, or `none` for the items assigned to nobody.', field: 'assigneeId')]
#[Describes('The field to sort on. A leading minus sorts from last to first. By since when, the oldest first, where left out.', field: 'sort')]
#[Filter('assigneeId', reads: 'assignee')]
final class ListQueueItemsRequest extends ApiRequest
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
            'assigneeId' => ['sometimes', 'string', 'regex:/^(?:'.QueueItems::UNASSIGNED.'|[A-Za-z0-9]{22,64})$/'],
            'sort' => ['sometimes', Rule::enum(QueueItemSort::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only the items assigned to the person of this id, or to nobody for `none`; null for every item.
     */
    public function assigneeId(): ?string
    {
        $value = $this->validated('assigneeId');

        return is_string($value) ? $value : null;
    }

    /**
     * The order asked for.
     */
    public function sort(): QueueItemSort
    {
        $sort = $this->validated('sort');

        return is_string($sort) ? QueueItemSort::from($sort) : QueueItemSort::Since;
    }
}
