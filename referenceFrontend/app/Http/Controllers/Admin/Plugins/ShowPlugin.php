<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiClient;
use App\ApiClient\ImportRunList;
use App\ApiClient\ImportRunState;
use App\ApiClient\Plugin;
use App\ApiClient\PluginFaultList;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\PluginPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * One plugin's page (docs/design.md ADM-4, INT-2, INT-4, INT-6, INT-11, INT-15, R575), by `readPlugin`:
 * the sections the API answers, in their order, and nothing else. Its settings section gives its
 * capability and interface version, the abilities it declares, the least authority its key needs, the
 * settings its manifest declares and whether each is set, and with it come its recent faults by
 * `listPluginFaults`, a page at a time. A secret setting is never shown back: the API sends none. Its
 * facts are a short list of lines. The problems with its settings the plugin reports lead, each as a
 * notice in the plugin's own words of what cannot be done and what to change. An import source's section of its runs brings the runs, by
 * `listImportRuns` for this source, filtered by state and a page at a time, and the form that starts a dry
 * run where the section says the person may.
 *
 * The forms for its settings, its state and its self-test are drawn enabled where the person may make
 * their calls. The self-test's form carries an idempotency key ({@see IdempotencyKeys}): a new one
 * each time the page is drawn, but after a test whose outcome is not known, where it is the one that was
 * sent, so a test sent twice is run once (API-4).
 *
 * Its presses act in place (public/assets/parts.js): Enable and Disable redraw the head,
 * with the status and the actions that now apply, the notice that it is not used here, and what it is
 * ({@see self::STATE}); Test it now redraws the head, with a new key, and its recent problems
 * ({@see self::TEST}). Start a dry run goes on to the run's page, a page of its own.
 */
final readonly class ShowPlugin
{
    /** The parts a change of the plugin's state redraws: the head, the notice that it is not used here, what it is, and the settings, whose form carries the plugin's version tag. */
    public const string STATE = 'pluginHead pluginUnfit pluginManifest pluginSettings';

    /** The parts Test it now redraws: the head, with the test's new key, and the recent problems, which a failed test may add to. */
    public const string TEST = 'pluginHead faultsList';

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
     * @param  Request  $request  The request, with the faults' `cursor`, and the runs' `runState` and
     *                            `runsCursor`, in its query.
     * @param  string  $pluginId  The installed plugin's id.
     */
    public function __invoke(Request $request, string $pluginId): View|Response|RedirectResponse
    {
        $plugin = $this->api->readPlugin($pluginId);
        if (! $plugin instanceof Plugin) {
            return $this->answers->unreadable($plugin, 'readPlugin', 'Plugin');
        }
        $page = $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId]);
        $settings = PluginPage::settings($plugin);
        $faults = $settings === null ? null : $this->api->listPluginFaults($pluginId, FormInput::query($request, 'cursor'), returnTotalSize: true);
        $importRuns = PluginPage::importRuns($plugin);
        $runState = ImportRunState::tryFrom(FormInput::query($request, 'runState') ?? '');
        $runs = $importRuns === null ? null : $this->api->listImportRuns($pluginId, $runState, FormInput::query($request, 'runsCursor'), returnTotalSize: true);
        $runFilter = array_filter(['pluginId' => $pluginId, 'runState' => $runState?->value]);

        return $this->views->make('admin.plugins.show', [
            'plugin' => $plugin,
            'settings' => $settings,
            'problems' => PluginPage::problems($plugin),
            'facts' => PluginPage::facts($plugin),
            'types' => PluginPage::types($plugin),
            'importRuns' => $importRuns,
            'runs' => $runs instanceof ImportRunList ? $runs->items : [],
            'runsRefusal' => $runs instanceof Refusal ? $this->refusals->forPerson($runs, 'listImportRuns') : null,
            'runState' => $runState,
            'runsPage' => $runs instanceof ImportRunList ? $runs : null,
            'firstRuns' => $this->urls->route('admin.plugins.show', $runFilter),
            'previousRuns' => $runs instanceof ImportRunList && $runs->previousCursor !== null ? $this->urls->route('admin.plugins.show', [...$runFilter, 'runsCursor' => $runs->previousCursor]) : null,
            'nextRuns' => $runs instanceof ImportRunList && $runs->nextCursor !== null ? $this->urls->route('admin.plugins.show', [...$runFilter, 'runsCursor' => $runs->nextCursor]) : null,
            'faults' => $faults instanceof PluginFaultList ? $faults->items : [],
            'faultsRefusal' => $faults instanceof Refusal ? $this->refusals->forPerson($faults, 'listPluginFaults') : null,
            'faultsPage' => $faults instanceof PluginFaultList ? $faults : null,
            'firstFaults' => $page,
            'previousFaults' => $faults instanceof PluginFaultList && $faults->previousCursor !== null ? $page.'?'.http_build_query(['cursor' => $faults->previousCursor]) : null,
            'nextFaults' => $faults instanceof PluginFaultList && $faults->nextCursor !== null ? $page.'?'.http_build_query(['cursor' => $faults->nextCursor]) : null,
            'mayChangeSettings' => $this->permissions->mayCall('changePluginSettings'),
            'testKey' => $this->keys->forForm($request, TestPlugin::FORM),
            'refusal' => $this->feedback->refusal(),
            'notice' => $this->feedback->notice(),
        ]);
    }
}
