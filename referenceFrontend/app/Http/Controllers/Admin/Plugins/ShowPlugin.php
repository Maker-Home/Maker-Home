<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Plugin;
use App\ApiClient\PluginFaultList;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * One plugin (docs/design.md ADM-4, INT-2, INT-4, INT-6, INT-11, INT-15), by `readPlugin`: its
 * capability and interface version, the abilities it declares, the least authority its key needs, the
 * settings its manifest declares and whether each is set, and its recent faults by `listPluginFaults`,
 * a page at a time. A secret setting is never shown back: the API sends none.
 *
 * The forms for its settings, its state and its self-test are offered to a person the API says holds
 * their permissions. The self-test's form carries an idempotency key ({@see IdempotencyKeys}): a new one
 * each time the page is drawn, but after a test whose outcome is not known, where it is the one that was
 * sent, so a test sent twice is run once (API-4).
 */
final readonly class ShowPlugin
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page.
     * @param  AdminFeedback  $feedback  What the last form's call said.
     * @param  RefusalsForPeople  $refusals  A refused list of faults as the page shows it.
     * @param  CurrentPerson  $permissions  Which forms to offer.
     * @param  IdempotencyKeys  $keys  The self-test's idempotency key.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private CurrentPerson $permissions,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the faults' `cursor` in its query.
     * @param  string  $pluginId  The installed plugin's id.
     */
    public function __invoke(Request $request, string $pluginId): View|Response|RedirectResponse
    {
        $plugin = $this->api->readPlugin($pluginId);
        if (! $plugin instanceof Plugin) {
            return $this->answers->unreadable($plugin, 'readPlugin', 'Plugin');
        }
        $faults = $this->api->listPluginFaults($pluginId, FormInput::query($request, 'cursor'));
        $page = $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId]);

        return $this->views->make('admin.plugins.show', [
            'plugin' => $plugin,
            'faults' => $faults instanceof PluginFaultList ? $faults->items : [],
            'faultsRefusal' => $faults instanceof PluginFaultList ? null : $this->refusals->forPerson($faults, 'listPluginFaults'),
            'firstFaults' => $page,
            'nextFaults' => $faults instanceof PluginFaultList && $faults->nextCursor !== null ? $page.'?'.http_build_query(['cursor' => $faults->nextCursor]) : null,
            'mayChangeSettings' => $this->permissions->holds(PermissionKey::SystemPluginChangeKeys),
            'mayManage' => $this->permissions->holds(PermissionKey::SystemPluginManage),
            'testKey' => $this->keys->forForm($request, TestPlugin::FORM),
            'refusal' => $this->feedback->refusal(),
            'notice' => $this->feedback->notice(),
        ]);
    }
}
