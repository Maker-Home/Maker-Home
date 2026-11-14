<?php

declare(strict_types=1);

namespace App\Http\Requests\Jobs;

use App\Enums\JobQueue\JobQueueItemState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use Illuminate\Validation\Rule;

/**
 * The input of listing the items of the job queue: only one state's or one kind's, if wanted, and the
 * page.
 */
#[Describes('Only items in this state.', field: 'state')]
#[Describes('Only items of this kind of work.', field: 'kind')]
final class ListJobQueueItemsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filters, and the paging fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'state' => ['sometimes', Rule::enum(JobQueueItemState::class)],
            'kind' => ['sometimes', 'string', 'max:100'],
            ...$this->pageRules(),
        ];
    }

    /**
     * The state asked for; null for every state.
     */
    public function state(): ?JobQueueItemState
    {
        $state = $this->validated('state');

        return is_string($state) ? JobQueueItemState::from($state) : null;
    }

    /**
     * The kind asked for; null for every kind.
     */
    public function kind(): ?string
    {
        $kind = $this->validated('kind');

        return is_string($kind) ? $kind : null;
    }
}
