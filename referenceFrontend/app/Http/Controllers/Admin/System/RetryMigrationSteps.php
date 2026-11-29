<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\System;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\Schedule;
use App\ApiClient\ScheduleJobRequest;
use App\Contracts\ProvenAction;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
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
 * failed (docs/design.md ADM-17, OPS-11, OPS-12): schedules the job that runs a migration's deferred
 * steps to run once, now, for that migration (scheduleJob), so the steps not yet done run, from the one
 * that failed, then the cleanup. It sends no word to run every step again. Scheduling a job asks a
 * reauthentication each time (SEC-59), through the one dialog that confirms it is you, as the Jobs page
 * does ({@see SystemScreenAnswers::carryOut()}).
 *
 * It goes back to the System status page as it was pressed on: the form carries the list's filters, its
 * page and the open view, read again by the list's reader. A refusal keeps the migration's name for that
 * page, which draws the refusal beside its Try again.
 */
final readonly class RetryMigrationSteps implements ProvenAction
{
    /** The schedulable job that runs a migration's deferred steps. */
    public const string JOB = 'database.deferredSteps';

    /**
     * @param  ApiClient  $api  The API.
     * @param  SystemScreenAnswers  $answers  Sends the browser on, through a reauthentication when one is needed.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  ListRegistry  $lists  The registered lists, the migrations among them.
     * @param  ListBars  $bars  The list's address.
     * @param  ClockInterface  $clock  Now, the moment it runs.
     */
    public function __construct(
        private ApiClient $api,
        private SystemScreenAnswers $answers,
        private RefusalsForPeople $refusals,
        private ListRegistry $lists,
        private ListBars $bars,
        private ClockInterface $clock,
    ) {}

    /**
     * Try it again.
     *
     * @param  Request  $request  The form, with the list's filters, its cursor and its open view, which is
     *                            offered again after a reauthentication.
     * @param  string  $migration  The migration's name, from the path.
     */
    public function __invoke(Request $request, string $migration): RedirectResponse
    {
        $list = $this->lists->named(MigrationList::ROUTE, MigrationList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->request->all()));
        $asked = FormInput::text($request, ListDeclaration::VIEW);
        $view = $asked !== '' && $this->bars->namesView($list, $asked) ? $asked : null;
        $page = $this->bars->address($list, $query, $view);

        return $this->answers->carryOut($this, $request, 'scheduleJob', [], ['migration' => $migration], [ShowSystemStatus::MIGRATION => $migration], $page, $page);
    }

    /**
     * Make the call.
     *
     * @param  array<string, mixed>  $data  `migration`, its name.
     */
    #[\Override]
    public function perform(array $data): string|ShownRefusal
    {
        $migration = is_string($data['migration'] ?? null) ? $data['migration'] : '';
        $scheduled = $this->api->scheduleJob(new ScheduleJobRequest(self::JOB, Schedule::Once, $this->clock->now(), ['migration' => $migration]));

        return $scheduled instanceof Refusal
            ? $this->refusals->forPerson($scheduled, 'scheduleJob')
            : "The deferred steps of {$migration} will run again in the background.";
    }
}
