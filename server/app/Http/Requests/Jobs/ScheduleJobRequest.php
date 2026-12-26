<?php

declare(strict_types=1);

namespace App\Http\Requests\Jobs;

use App\Enums\Scheduling\Schedule;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Scheduling\JobParameterValue;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;

/**
 * The input of scheduling a job (OPS-12): the job's key, its schedule, the time of a
 * one-off job, and its parameters. Whether the job declares itself schedulable and takes those
 * parameters is the scheduled jobs' own check, answered as `notSchedulable`.
 */
#[Example(['job' => 'sendRenewalReminders', 'schedule' => 'daily', 'parameters' => ['daysAhead' => 14]])]
#[Describes('The key of a schedulable job.', field: 'job')]
#[Describes('When to run, where the schedule is once.', field: 'runAt')]
#[Describes('The values of the parameters the job declares, by name, each checked against what the job declares.', field: 'parameters')]
final class ScheduleJobRequest extends ApiRequest
{
    /**
     * The formats a time is accepted in: ISO 8601 with an offset or `Z`, with no fraction of a second, with
     * milliseconds or with microseconds.
     */
    private const string MOMENT_FORMATS = 'Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.up';

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'job' => ['required', 'string', 'min:1', 'max:200'],
            'schedule' => ['required', Rule::enum(Schedule::class)],
            'runAt' => ['sometimes', 'nullable', 'string', 'date_format:'.self::MOMENT_FORMATS],
            'parameters' => ['sometimes', 'array'],
            'parameters.*' => [new JobParameterValue],
        ];
    }

    /**
     * The job's key.
     */
    public function job(): string
    {
        return (string) $this->validated('job');
    }

    /**
     * Its schedule.
     */
    public function schedule(): Schedule
    {
        return Schedule::from((string) $this->validated('schedule'));
    }

    /**
     * When a one-off job runs; null when no time was given.
     */
    public function runAt(): ?\DateTimeImmutable
    {
        $runAt = $this->validated('runAt');

        return is_string($runAt) ? CarbonImmutable::parse($runAt)->utc()->toDateTimeImmutable() : null;
    }

    /**
     * Its parameters, by name.
     *
     * @return array<array-key, mixed>
     */
    public function parameters(): array
    {
        $parameters = $this->validated('parameters');

        return is_array($parameters) ? $parameters : [];
    }
}
