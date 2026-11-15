<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiClient;
use App\ApiClient\Capability;
use App\ApiClient\PermissionKey;
use App\ApiClient\Plugin;
use App\ApiClient\PluginList;
use App\ApiClient\PluginState;
use App\ApiClient\Refusal;
use App\ApiClient\Role;
use App\ApiClient\RoleList;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\PluginPage;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/queues/{queueKey}/settings`: a queue's settings (docs/design.md QUE-3, QUE-4, SLK-6,
 * readQueue), for a holder of the queue's manage permission: the roles that work it, chosen from the
 * roles (listRoles), and whether it posts a daily summary or each new item to shared places, each place
 * at a message transport in use that carries chat to a shared place (listPlugins), the only ones
 * changeQueue takes. Roles and transports are asked only of a person who may
 * see them; where they may not, or the API refuses, what the queue holds is still shown by its ids and
 * kept as it is. The form is changed with changeQueue ({@see ChangeQueue}).
 */
final readonly class ShowQueueSettings
{
    /** The most roles and transports offered: the largest page the API gives. */
    private const int MOST = 200;

    /** How many empty rows the form offers for a new shared place. */
    public const int NEW_PLACES = 2;

    /** The most shared places a queue posts to, as the contract allows. */
    public const int MOST_PLACES = 10;

    /** The abilities a message transport declares when it can post to a shared place (SLK-6). */
    private const array POSTS_TO_A_PLACE = ['carriesChat', 'toSharedPlace'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may see.
     * @param  QueueItemForm  $forms  The queue the path names.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes a part's refusal fit to show.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private QueueItemForm $forms,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $queueKey  The queue's key, from the path.
     */
    public function __invoke(string $queueKey): Response
    {
        $queue = $this->api->readQueue($this->forms->queue($queueKey));
        if ($queue instanceof Refusal) {
            return $this->pages->refusedPage($queue, 'readQueue', 'Queue settings');
        }

        return new Response($this->views->make('admin.queues.settings', [
            'queue' => $queue,
            'roles' => $this->roles(),
            'transports' => $this->transports(),
        ])->render());
    }

    /**
     * The roles a queue can be given to.
     *
     * @return list<Role>|ShownRefusal|null Null where the person may not list roles.
     */
    private function roles(): array|ShownRefusal|null
    {
        if (! $this->access->holds(PermissionKey::SystemRoleView)) {
            return null;
        }
        $roles = $this->api->listRoles(null, self::MOST);

        return $roles instanceof RoleList ? $roles->items : $this->refusals->forPerson($roles, 'listRoles');
    }

    /**
     * The message transports in use a shared place can be at: those that declare both abilities of
     * posting to one.
     *
     * @return list<Plugin>|ShownRefusal|null Null where the person may not list plugins.
     */
    private function transports(): array|ShownRefusal|null
    {
        if (! $this->access->holds(PermissionKey::SystemPluginView)) {
            return null;
        }
        $plugins = $this->api->listPlugins(Capability::MessageTransportInterface, PluginState::InUse, null, self::MOST);
        if (! $plugins instanceof PluginList) {
            return $this->refusals->forPerson($plugins, 'listPlugins');
        }

        return array_values(array_filter($plugins->items, static fn (Plugin $plugin): bool => array_diff(self::POSTS_TO_A_PLACE, PluginPage::settings($plugin)->abilities ?? []) === []));
    }
}
