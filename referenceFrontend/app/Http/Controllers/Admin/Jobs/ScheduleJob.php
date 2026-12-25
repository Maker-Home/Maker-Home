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
use App\Services\Admin\SystemScreenResponses;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `POST /admin/jobs/schedulable/{job}`: put a schedulable job on a schedule, or run it once now, which asks
 * for a reauthentication each time (OPS-12, AUD-4, SEC-59).
 *
 * Running now is scheduling it to run once, at this moment: the scheduler runs a one-off job whose time
 * has passed, in the background, and removes it. A time to run once is typed in the organization's time
 * zone and sent in UTC. Each parameter goes as the type the job declares: a number as a number, a yes or
 * no as true or false; a parameter left empty is not sent, and the API checks the rest against what the
 * job declares. It goes with the idempotency key the form carries, so a second press schedules the job
 * once (API-4); a job run now is scheduled at the moment the form was drawn, which the form keeps with its
 * key, so a press again after an answer whose outcome is not known is the same call. A one-off job whose
 * time has passed runs at once.
 */
final readonly class ScheduleJob implements ProvenAction
{
    /** The form's field that carries the moment the form was drawn, at which a job run now is scheduled. */
    public const string DRAWN_AT = 'drawnAt';

    /**
     * @param  SystemScreenResponses  $responses  Sends the browser on, through a reauthentication when one is needed.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  OrganizationTime  $time  The zone a time to run is typed in.
     * @param  ClockInterface  $clock  Now, for running it now.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private SystemScreenResponses $responses,
        private RefusalsForPeople $refusals,
        private OrganizationTime $time,
        private ClockInterface $clock,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send the schedule.
     *
     * @param  Request  $request  The form: `schedule`, `runAt`, `parameters[name]` with `types[name]`,
     *                            `runNow`, 1 where it runs once now, and the idempotency key. A refused
     *                            form is put back as it was chosen, `runNow`, `schedule` and the key.
     * @param  string  $job  The job's key, from the path.
     */
    public function __invoke(Request $request, string $job): RedirectResponse
    {
        $runNow = $request->input('runNow') === '1';
        $schedule = $runNow ? Schedule::Once->value : $request->input('schedule');
        $schedule = is_string($schedule) ? $schedule : '';
        $typedRunAt = $request->input('runAt');
        $typedRunAt = is_string($typedRunAt) ? $typedRunAt : '';
        $runAt = $runNow ? $this->drawnAt($request) : ($schedule === Schedule::Once->value ? $this->time->fromField($typedRunAt, 'runAt') : null);
        $parameters = [];
        $key = FormInput::filled($request, IdempotencyKeys::FIELD);
        $input = ['runNow' => $runNow ? '1' : '0', 'schedule' => $request->string('schedule')->toString(), 'runAt' => $typedRunAt, IdempotencyKeys::FIELD => $key ?? '', self::DRAWN_AT => FormInput::text($request, self::DRAWN_AT)];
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
        if ($runAt instanceof ShownRefusal) {
            return $this->responses->refused($runAt, $request, $input, $page);
        }

        return $this->responses->carryOut(
            $this,
            $request,
            'scheduleJob',
            [],
            ['job' => $job, 'schedule' => $schedule, 'runAt' => $runAt?->format(\DateTimeInterface::ATOM), 'parameters' => $parameters, 'runNow' => $runNow, 'idempotencyKey' => $key],
            $input,
            $page,
            $this->urls->route('admin.jobs'),
        );
    }

    /**
     * Make the call.
     *
     * @param  array<string, mixed>  $data  `job`, `schedule`, `runAt` (ISO 8601 or null), `parameters`, `runNow`
     *                                      and `idempotencyKey`, null where none was sent.
     */
    #[\Override]
    public function perform(array $data): string|ShownRefusal
    {
        $schedule = Schedule::tryFrom(is_string($data['schedule'] ?? null) ? $data['schedule'] : '');
        if ($schedule === null) {
            return new ShownRefusal(RefusalCode::InvalidArgument->value, 'Nothing was scheduled. Choose when the job runs.', ['schedule' => 'Choose when the job runs.']);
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
        $scheduled = $this->api->scheduleJob($request, is_string($data['idempotencyKey'] ?? null) ? $data['idempotencyKey'] : null);
        if ($scheduled instanceof Refusal) {
            return $this->refusals->forPerson($scheduled, 'scheduleJob');
        }

        return ($data['runNow'] ?? false) === true ? 'Job started' : 'Job scheduled';
    }

    /**
     * The moment the form was drawn, as it sent it; now where it sent none that reads as a moment.
     *
     * @param  Request  $request  The form.
     */
    private function drawnAt(Request $request): \DateTimeImmutable
    {
        $sent = FormInput::text($request, self::DRAWN_AT);
        $drawn = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $sent);

        return $drawn === false ? $this->clock->now() : $drawn;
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
