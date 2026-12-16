<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\ApiPool;
use App\ApiClient\Capability;
use App\ApiClient\Plugin;
use App\ApiClient\PluginList;
use App\ApiClient\PluginState;
use App\ApiClient\Refusal;
use App\ApiClient\Role;
use App\ApiClient\RoleList;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\PluginPage;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/task-lists/{taskListKey}/settings`: a task list's settings (docs/design.md QUE-3, QUE-4, SLK-6,
 * readTaskList), for a holder of the task list's manage permission: the roles that work it, chosen from the
 * roles (listRoles), and whether it posts a daily summary or each new task to destinations, each place
 * at a message transport in use that carries chat to a destination (listPlugins), the only ones
 * changeTaskList takes. Roles and transports are asked only of a person who may
 * see them; where they may not, or the API refuses, what the task list holds is still shown by its ids and
 * kept as it is. The form is changed with changeTaskList ({@see ChangeTaskList}).
 */
final readonly class ShowTaskListSettings
{
    /** The most roles and transports offered: the largest page the API gives. */
    private const int MOST = 200;

    /** The abilities a message transport declares when it can post to a destination (SLK-6). */
    private const array POSTS_TO_A_DESTINATION = ['carriesChat', 'postsToDestinations'];

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may see.
     * @param  TaskForm  $forms  The task list the path names.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes a part's refusal fit to show.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private TaskForm $forms,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $taskListKey  The task list's key, from the path.
     */
    public function __invoke(string $taskListKey): Response
    {
        $this->access->token();
        $taskList = $this->pool->readTaskList($this->forms->taskList($taskListKey))->answer();
        if ($taskList instanceof Refusal) {
            return $this->pages->refusedPage($taskList, 'readTaskList', 'List settings');
        }

        return new Response($this->views->make('admin.taskLists.settings', [
            'taskList' => $taskList,
            'roles' => $this->roles(),
            'transports' => $this->transports(),
        ])->render());
    }

    /**
     * The roles a task list can be given to.
     *
     * @return list<Role>|ShownRefusal|null Null where the person may not list roles.
     */
    private function roles(): array|ShownRefusal|null
    {
        if (! $this->access->mayCall('listRoles')) {
            return null;
        }
        $roles = $this->pool->listRoles(null, self::MOST)->answer();

        return $roles instanceof RoleList ? $roles->items : $this->refusals->forPerson($roles, 'listRoles');
    }

    /**
     * The message transports in use a destination can be at: those that declare both abilities of
     * posting to one.
     *
     * @return list<Plugin>|ShownRefusal|null Null where the person may not list plugins.
     */
    private function transports(): array|ShownRefusal|null
    {
        if (! $this->access->mayCall('listPlugins')) {
            return null;
        }
        $plugins = $this->pool->listPlugins(Capability::MessageTransportInterface, PluginState::InUse, null, self::MOST)->answer();
        if (! $plugins instanceof PluginList) {
            return $this->refusals->forPerson($plugins, 'listPlugins');
        }

        return array_values(array_filter($plugins->items, static fn (Plugin $plugin): bool => array_diff(self::POSTS_TO_A_DESTINATION, PluginPage::settings($plugin)->abilities ?? []) === []));
    }
}
