<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiPool;
use App\ApiClient\Capability;
use App\ApiClient\PendingCall;
use App\ApiClient\Plugin;
use App\ApiClient\PluginList;
use App\ApiClient\PluginState;
use App\ApiClient\Refusal;
use App\ApiClient\Report;
use App\ApiClient\ReportList;
use App\ApiClient\Role;
use App\ApiClient\RoleList;
use App\ApiClient\SavedView;
use App\Contracts\PooledReader;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\PluginPage;
use App\Support\Api\ShownRefusal;
use Illuminate\Container\Attributes\Scoped;

/**
 * What the list of schedules names and the new schedule's form offers (REP-5): the
 * reports the caller may run (`listReports`), their own saved views, the roles (`listRoles`) and the
 * message transports in use that post to a destination (`listPlugins`). Roles and transports are asked
 * only of a person who may see them; where they may not, or the API refuses, a schedule is still shown
 * and the form says what it cannot offer. A page asks for the three first ({@see ask()}), so they are sent
 * together with its other reads.
 */
#[Scoped]
final class ScheduleChoices implements PooledReader
{
    /** The largest page the API gives. */
    private const int MOST = 200;

    /** The abilities a message transport declares when it can post to a destination (SLK-6). */
    private const array POSTS_TO_A_DESTINATION = ['carriesChat', 'postsToDestinations'];

    /** @var ?PendingCall<ReportList> The reports, asked; null until they are. */
    private ?PendingCall $askedReports = null;

    /** @var ?PendingCall<RoleList> The roles, asked; null until they are, or where the person may not list them. */
    private ?PendingCall $askedRoles = null;

    /** @var ?PendingCall<PluginList> The message transports, asked; null until they are, or where the person may not list plugins. */
    private ?PendingCall $askedTransports = null;

    /** Whether the three were asked in this request. */
    private bool $asked = false;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ReportViews  $views  The caller's saved views.
     * @param  CurrentPerson  $access  What the person may see.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly ReportViews $views,
        private readonly CurrentPerson $access,
        private readonly RefusalsForPeople $refusals,
    ) {}

    /**
     * Ask, in the request's pool and once, for the reports, and for the roles and the message transports
     * where the person may list them.
     */
    #[\Override]
    public function ask(): void
    {
        if ($this->asked) {
            return;
        }
        $this->asked = true;
        $this->askedReports = $this->pool->listReports(limit: ListReports::PAGE);
        $this->askedRoles = $this->access->mayCall('listRoles') ? $this->pool->listRoles(null, self::MOST) : null;
        $this->askedTransports = $this->access->mayCall('listPlugins') ? $this->pool->listPlugins(Capability::MessageTransportInterface, PluginState::InUse, null, self::MOST) : null;
    }

    /**
     * Ask, in the request's pool, for the first page of the caller's own saved views of each of some
     * reports, as {@see views()} reads them.
     *
     * @param  list<string>  $reportKeys  The reports whose views are named or offered.
     */
    public function askViews(array $reportKeys): void
    {
        foreach (array_unique($reportKeys) as $reportKey) {
            $this->views->ask($reportKey);
        }
    }

    /**
     * The reports the caller may run, by key.
     *
     * @return array<string, Report>|ShownRefusal
     */
    public function reports(): array|ShownRefusal
    {
        $this->ask();
        $reports = ListReports::every($this->pool, $this->askedReports?->answer() ?? $this->pool->listReports(limit: ListReports::PAGE)->answer());
        if ($reports instanceof Refusal) {
            return $this->refusals->forPerson($reports, 'listReports');
        }
        $byKey = [];
        foreach ($reports as $report) {
            $byKey[$report->key] = $report;
        }

        return $byKey;
    }

    /**
     * The caller's own saved views of some reports, by id, each report's read by its key.
     *
     * @param  list<string>  $reportKeys  The reports whose views are named or offered.
     * @return array<string, SavedView>|ShownRefusal
     */
    public function views(array $reportKeys): array|ShownRefusal
    {
        $views = $this->views->ofEach($reportKeys);
        if (! is_array($views)) {
            return $this->refusals->forPerson($views, 'listSavedViews');
        }
        $byId = [];
        foreach ($views as $view) {
            $byId[$view->id] = $view;
        }

        return $byId;
    }

    /**
     * The roles a schedule can be sent to, by id.
     *
     * @return array<string, Role>|ShownRefusal|null Null where the person may not list roles.
     */
    public function roles(): array|ShownRefusal|null
    {
        $this->ask();
        if ($this->askedRoles === null) {
            return null;
        }
        $roles = $this->askedRoles->answer();
        if (! $roles instanceof RoleList) {
            return $this->refusals->forPerson($roles, 'listRoles');
        }
        $byId = [];
        foreach ($roles->items as $role) {
            $byId[$role->id] = $role;
        }

        return $byId;
    }

    /**
     * The message transports in use that post to a destination, by id.
     *
     * @return array<string, Plugin>|ShownRefusal|null Null where the person may not list plugins.
     */
    public function transports(): array|ShownRefusal|null
    {
        $this->ask();
        if ($this->askedTransports === null) {
            return null;
        }
        $plugins = $this->askedTransports->answer();
        if (! $plugins instanceof PluginList) {
            return $this->refusals->forPerson($plugins, 'listPlugins');
        }
        $byId = [];
        foreach ($plugins->items as $plugin) {
            if (array_diff(self::POSTS_TO_A_DESTINATION, PluginPage::settings($plugin)->abilities ?? []) === []) {
                $byId[$plugin->id] = $plugin;
            }
        }

        return $byId;
    }
}
