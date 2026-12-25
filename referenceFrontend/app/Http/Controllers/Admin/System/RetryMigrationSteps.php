<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\System;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\Schedule;
use App\ApiClient\ScheduleJobRequest;
use App\Contracts\ProvenAction;
use App\Services\Admin\SystemScreenResponses;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `POST /admin/system/migrations/{migration}/retry`: Try again, on a migration whose deferred steps
 * failed (ADM-17, OPS-11, OPS-12): schedules the job that runs a migration's deferred
 * steps to run once, now, for that migration (scheduleJob), so the steps still waiting run, from the one
 * that failed, then the cleanup. It sends no word to run every step again. Scheduling a job asks a
 * reauthentication each time (SEC-59), through the one dialog that confirms it is you.
 * It goes back to the System status page as it was pressed on: the form carries the list's filters, its
 * page and the open view, read again by the list's reader. A refusal keeps the migration's name for that
 * page, which draws the refusal beside its Try again. It goes with the idempotency key the form carries, and
 * schedules the steps at the moment the page was drawn, which the form keeps with its key, so a press again
 * after an answer whose outcome is not known is the same call and schedules them once (API-4); a one-off job
 * whose time has passed runs at once.
 */
final readonly class RetryMigrationSteps implements ProvenAction
{
    /** The schedulable job that runs a migration's deferred steps. */
    public const string JOB = 'database.deferredSteps';

    /** The form's field that carries the moment the page was drawn, at which the steps are scheduled. */
    public const string DRAWN_AT = 'drawnAt';

    /**
     * @param  ApiClient  $api  The API.
     * @param  SystemScreenResponses  $responses  Sends the browser on, through a reauthentication when one is needed.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  ListRegistry  $lists  The registered lists, the migrations among them.
     * @param  ListBars  $bars  The list's address.
     * @param  ClockInterface  $clock  Now, the moment it runs.
     */
    public function __construct(
        private ApiClient $api,
        private SystemScreenResponses $responses,
        private RefusalsForPeople $refusals,
        private ListRegistry $lists,
        private ListBars $bars,
        private ClockInterface $clock,
    ) {}

    /**
     * Try it again, from the form with the list's filters, its cursor and its open view, which is offered
     * again after a reauthentication.
     */
    public function __invoke(Request $request, string $migration): RedirectResponse
    {
        $list = $this->lists->named(MigrationList::ROUTE, MigrationList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->request->all()));
        $asked = FormInput::text($request, ListDeclaration::VIEW);
        $view = $asked !== '' && $this->bars->namesView($list, $asked) ? $asked : null;
        $page = $this->bars->url($list, $query, $view);

        $key = FormInput::filled($request, IdempotencyKeys::FIELD);
        $sent = FormInput::text($request, self::DRAWN_AT);
        $drawn = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $sent);

        return $this->responses->carryOut($this, $request, 'scheduleJob', [],
            ['migration' => $migration, 'idempotencyKey' => $key, 'runAt' => $drawn === false ? $this->clock->now() : $drawn],
            [ShowSystemStatus::MIGRATION => $migration, IdempotencyKeys::FIELD => $key ?? '', self::DRAWN_AT => $sent], $page, $page);
    }

    /**
     * Make the call.
     *
     * @param  array<string, mixed>  $data  `migration`, its name; `idempotencyKey`, null where none was sent;
     *                                      and `runAt`, the moment it is scheduled at.
     */
    #[\Override]
    public function perform(array $data): string|ShownRefusal
    {
        $migration = is_string($data['migration'] ?? null) ? $data['migration'] : '';
        $runAt = ($data['runAt'] ?? null) instanceof \DateTimeImmutable ? $data['runAt'] : $this->clock->now();
        $key = is_string($data['idempotencyKey'] ?? null) ? $data['idempotencyKey'] : null;
        $scheduled = $this->api->scheduleJob(new ScheduleJobRequest(self::JOB, Schedule::Once, $runAt, ['migration' => $migration]), $key);

        return $scheduled instanceof Refusal
            ? $this->refusals->forPerson($scheduled, 'scheduleJob')
            : 'Steps scheduled';
    }
}
