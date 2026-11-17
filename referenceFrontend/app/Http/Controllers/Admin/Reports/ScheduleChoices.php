<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiClient;
use App\ApiClient\Capability;
use App\ApiClient\PermissionKey;
use App\ApiClient\Plugin;
use App\ApiClient\PluginList;
use App\ApiClient\PluginState;
use App\ApiClient\Report;
use App\ApiClient\ReportList;
use App\ApiClient\Role;
use App\ApiClient\RoleList;
use App\ApiClient\SavedView;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\PluginPage;
use App\Support\Api\ShownRefusal;

/**
 * What the list of schedules names and the new schedule's form offers (docs/design.md REP-5): the
 * reports the caller may run (`listReports`), their own saved views, the roles (`listRoles`) and the
 * message transports in use that post to a shared place (`listPlugins`). Roles and transports are asked
 * only of a person who may see them; where they may not, or the API refuses, a schedule is still shown
 * and the form says what it cannot offer.
 */
final readonly class ScheduleChoices
{
    /** The largest page the API gives. */
    private const int MOST = 200;

    /** The abilities a message transport declares when it can post to a shared place (SLK-6). */
    private const array POSTS_TO_A_PLACE = ['carriesChat', 'toSharedPlace'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  ReportViews  $views  The caller's saved views.
     * @param  CurrentPerson  $access  What the person may see.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     */
    public function __construct(
        private ApiClient $api,
        private ReportViews $views,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The reports the caller may run, by key.
     *
     * @return array<string, Report>|ShownRefusal
     */
    public function reports(): array|ShownRefusal
    {
        $reports = $this->api->listReports();
        if (! $reports instanceof ReportList) {
            return $this->refusals->forPerson($reports, 'listReports');
        }
        $byKey = [];
        foreach ($reports->items as $report) {
            $byKey[$report->key] = $report;
        }

        return $byKey;
    }

    /**
     * The caller's own saved views of some reports, by id, each report's read by its key; none for a
     * person who keeps no views.
     *
     * @param  list<string>  $reportKeys  The reports whose views are named or offered.
     * @return array<string, SavedView>|ShownRefusal
     */
    public function views(array $reportKeys): array|ShownRefusal
    {
        if (! $this->access->holds(PermissionKey::ReportsSavedViewOwn)) {
            return [];
        }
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
        if (! $this->access->holds(PermissionKey::SystemRoleView)) {
            return null;
        }
        $roles = $this->api->listRoles(null, self::MOST);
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
     * The message transports in use that post to a shared place, by id.
     *
     * @return array<string, Plugin>|ShownRefusal|null Null where the person may not list plugins.
     */
    public function transports(): array|ShownRefusal|null
    {
        if (! $this->access->holds(PermissionKey::SystemPluginPageView)) {
            return null;
        }
        $plugins = $this->api->listPlugins(Capability::MessageTransportInterface, PluginState::InUse, null, self::MOST);
        if (! $plugins instanceof PluginList) {
            return $this->refusals->forPerson($plugins, 'listPlugins');
        }
        $byId = [];
        foreach ($plugins->items as $plugin) {
            if (array_diff(self::POSTS_TO_A_PLACE, PluginPage::settings($plugin)->abilities ?? []) === []) {
                $byId[$plugin->id] = $plugin;
            }
        }

        return $byId;
    }
}
