<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Jobs;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\Schedule;
use App\ApiClient\ScheduleJobRequest;
use App\Contracts\ProvenAction;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `POST /admin/jobs/schedulable/{job}`: put a schedulable job on a schedule, or run it once now
 * (scheduleJob, docs/design.md OPS-12, AUD-4), which asks for a reauthentication each time (SEC-59).
 *
 * Running now is scheduling it to run once, at this moment: the scheduler runs a one-off job whose time
 * has passed, in the background, and removes it. A time to run once is typed in the organization's time
 * zone and sent in UTC. Each parameter goes as the type the job declares: a number as a number, a yes or
 * no as true or false; a parameter left empty is not sent, and the API checks the rest against what the
 * job declares.
 */
final readonly class ScheduleJob implements ProvenAction
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  SystemScreenAnswers  $answers  Sends the browser on, through a reauthentication when one is needed.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  OrganizationTime  $time  The zone a time to run is typed in.
     * @param  ClockInterface  $clock  Now, for running it now.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private SystemScreenAnswers $answers,
        private RefusalsForPeople $refusals,
        private OrganizationTime $time,
        private ClockInterface $clock,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send the schedule.
     *
     * @param  Request  $request  The form: `schedule`, `runAt`, `parameters[name]` with `types[name]`,
     *                            and `runNow`, 1 where it runs once now. A refused form is put back as
     *                            it was chosen, `runNow` and `schedule` both.
     * @param  string  $job  The job's key, from the path.
     */
    public function __invoke(Request $request, string $job): RedirectResponse
    {
        $runNow = $request->input('runNow') === '1';
        $schedule = $runNow ? Schedule::Once->value : $request->input('schedule');
        $schedule = is_string($schedule) ? $schedule : '';
        $typedRunAt = $request->input('runAt');
        $typedRunAt = is_string($typedRunAt) ? $typedRunAt : '';
        $runAt = $runNow ? $this->clock->now() : ($schedule === Schedule::Once->value ? $this->time->fromField($typedRunAt, 'runAt') : null);
        $parameters = [];
        $input = ['runNow' => $runNow ? '1' : '0', 'schedule' => $request->string('schedule')->toString(), 'runAt' => $typedRunAt];
        $given = $request->input('parameters');
        $types = $request->input('types');
        foreach (is_array($given) ? $given : [] as $name => $value) {
            if (! is_string($value) || $value === '') {
                continue;
            }
            $type = is_array($types) && is_string($types[$name] ?? null) ? $types[$name] : 'string';
            $parameters[(string) $name] = self::valueOf($type, $value);
            $input['parameters.'.$name] = $value;
        }
        $page = $this->urls->route('admin.jobs.schedule', ['job' => $job]);

        return $this->answers->carryOut(
            $this,
            $request,
            'scheduleJob',
            [],
            ['job' => $job, 'schedule' => $schedule, 'runAt' => $runAt instanceof \DateTimeInterface ? $runAt->format(\DateTimeInterface::ATOM) : null, 'refused' => $runAt instanceof ShownRefusal ? $runAt : null, 'parameters' => $parameters, 'runNow' => $runNow],
            $input,
            $page,
            $this->urls->route('admin.jobs'),
        );
    }

    /**
     * Make the call.
     *
     * @param  array<string, mixed>  $data  `job`, `schedule`, `runAt` (ISO 8601 or null), `refused` (the
     *                                      refusal of the typed run time, or null), `parameters` and `runNow`.
     */
    #[\Override]
    public function perform(array $data): string|ShownRefusal
    {
        if (($data['refused'] ?? null) instanceof ShownRefusal) {
            return $data['refused'];
        }
        $schedule = Schedule::tryFrom(is_string($data['schedule'] ?? null) ? $data['schedule'] : '');
        if ($schedule === null) {
            return new ShownRefusal(RefusalCode::Malformed->value, 'Nothing was scheduled. Choose when the task runs.', ['schedule' => 'Choose when the task runs.']);
        }
        $runAt = is_string($data['runAt'] ?? null) ? new \DateTimeImmutable($data['runAt']) : null;
        $parameters = is_array($data['parameters'] ?? null) ? $data['parameters'] : [];
        $job = is_string($data['job'] ?? null) ? $data['job'] : '';
        $request = new ScheduleJobRequest(
            $job,
            $schedule,
            $schedule === Schedule::Once ? $runAt : Omitted::Field,
            $parameters === [] ? Omitted::Field : $parameters,
        );
        $scheduled = $this->api->scheduleJob($request);
        if ($scheduled instanceof Refusal) {
            return $this->refusals->forPerson($scheduled, 'scheduleJob');
        }

        return ($data['runNow'] ?? false) === true
            ? "The job {$scheduled->job} will run now, in the background."
            : "The job {$scheduled->job} is scheduled.";
    }

    /**
     * The value to send for a parameter, as the type the job declares. A whole number longer than PHP
     * holds exactly (more than 18 digits) goes as the text typed, for the API to refuse in its own words,
     * never as the largest number or a rounded one.
     *
     * @param  string  $type  `string`, `number` or `boolean`.
     * @param  string  $text  What was typed or chosen.
     */
    private static function valueOf(string $type, string $text): string|int|float|bool
    {
        $wholeNumber = FormInput::wholeNumberOf($text);

        return match (true) {
            $type === 'number' && $wholeNumber !== null => $wholeNumber,
            $type === 'number' && is_numeric($text) && preg_match('/^-?[0-9]{19,}$/', $text) !== 1 => (float) $text,
            $type === 'boolean' && in_array($text, ['true', 'false'], true) => $text === 'true',
            default => $text,
        };
    }
}
