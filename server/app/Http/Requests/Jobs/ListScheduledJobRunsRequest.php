<?php

declare(strict_types=1);

namespace App\Http\Requests\Jobs;

use App\Enums\Scheduling\ScheduledJobRunState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing the runs of scheduled jobs: only one job's, one row's or one state's, if wanted,
 * and the page.
 */
#[Describes('Only runs of the job with this key.', field: 'job')]
#[Describes('Only runs of this job a person scheduled.', field: 'scheduledJobId')]
#[Describes('Only runs with this state.', field: 'state')]
#[Filter('job')]
#[Filter('scheduledJobId')]
#[Filter('state')]
final class ListScheduledJobRunsRequest extends ApiRequest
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
            'job' => ['sometimes', 'string', 'max:200'],
            'scheduledJobId' => ['sometimes', 'string', 'regex:'.InputIdNames::ID_PATTERN],
            'state' => ['sometimes', Rule::enum(ScheduledJobRunState::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The job's key asked for; null for every job.
     */
    public function job(): ?string
    {
        $job = $this->validated('job');

        return is_string($job) ? $job : null;
    }

    /**
     * The row asked for; null for every run.
     */
    public function scheduledJobId(): ?string
    {
        $id = $this->validated('scheduledJobId');

        return is_string($id) ? $id : null;
    }

    /**
     * The state asked for; null for every state.
     */
    public function state(): ?ScheduledJobRunState
    {
        $state = $this->validated('state');

        return is_string($state) ? ScheduledJobRunState::from($state) : null;
    }
}
