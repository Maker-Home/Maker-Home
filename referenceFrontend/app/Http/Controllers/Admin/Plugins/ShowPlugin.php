<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\AccountingBalanceLineList;
use App\ApiClient\ApiPool;
use App\ApiClient\Capability;
use App\ApiClient\ImportRunList;
use App\ApiClient\ImportRunState;
use App\ApiClient\ImportRunType;
use App\ApiClient\MessageDestination;
use App\ApiClient\Plugin;
use App\ApiClient\PluginFaultList;
use App\ApiClient\PluginSection;
use App\ApiClient\PluginSetting;
use App\ApiClient\Refusal;
use App\ApiClient\TaskListKey;
use App\ApiClient\TaskListList;
use App\Http\Controllers\Admin\Home\ShowHome;
use App\Http\Controllers\Admin\Imports\StartImportRun;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenResponses;
use App\Services\Admin\TransportDestinations;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\PluginPage;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/plugins/{pluginId}`: one plugin's page, which is its form under its head, with what it is as
 * text, its settings as the form, its connection where it connects by OAuth, and the sections the read
 * gives it, in the read's order (ADM-1, ADM-4, INT-2, INT-4, INT-6, INT-11, INT-15, INT-17, PAY-15, QBO-6,
 * QBO-8).
 *
 * Opened from the list of plugins, it steps through that list as it was filtered; opened from another page
 * of the admin screens, Back alone leads there; opened any other way, Back alone leads to Plugins. The
 * problems with its settings the plugin reports lead, each a notice in the plugin's own words. Each setting
 * is drawn by the type its manifest declares, a key never drawn back, a pick from the plugin's own list by
 * a search of it, and a map of picks as a table of the core's entries. The Connection section stands
 * outside the form, since its presses lead to its company or revoke its tokens. An accounting plugin's
 * Postings section is left out where the person works no such list. A type of section this frontend does
 * not know is passed over. A plugin with no setting an admin may change, and a person the API shows no
 * settings, have no form and no Save; a person shown no settings sees no status, no act and no setting.
 * Test the connection carries an idempotency key: a new one each time the page is drawn, but after a test
 * whose outcome is not known, the one that was sent, so a test sent twice is run once (API-4). Every act,
 * Save and the fields are drawn disabled, with the kit's words, where the person may not make the call.
 * Every form of the page carries the page it was opened from. Save, Enable and Disable redraw the head,
 * the notices, what it is and the form in place, from the plugin as it stands with its new version tag,
 * the page asking first where the form holds changes not saved; Test redraws the head, with a new key, and
 * its recent problems. A form that holds a key's field is sent as a page by the script, whatever it names.
 * Start a dry run goes on to the run's page, a page of its own. The sections the plugin describes follow
 * its facts, each drawn by its type, a section an action opens only where it opens it, and a table a page
 * at a time, its later page read beside the plugin; a press of one of its actions redraws the head and
 * those sections.
 */
final readonly class ShowPlugin
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'pluginSettingsForm';

    /** The part that holds the form. */
    public const string FORM_PART = 'pluginSettings';

    /** The parts Save, Discard, Enable and Disable redraw: the head, the notice that it is not used here, what it is, and the part that holds the form, whose form carries the plugin's version tag. */
    public const string STATE = 'pluginHead pluginUnfit pluginManifest '.self::FORM_PART;

    /** The parts Disconnect redraws: those Save redraws, and the connection. */
    public const string CONNECTION = self::STATE.' pluginConnection';

    /** The parts Test the connection redraws: the head, with the test's new key, and the recent problems, which a failed test may add to. */
    public const string TEST = 'pluginHead faultsList';

    /** The parts a press of one of the plugin's own actions redraws: the head, the notice that it is not used here, and the sections the plugin describes. */
    public const string SECTIONS = 'pluginHead pluginUnfit pluginSections';

    /** The query field that names the table of the plugin's own a page of rows is asked of. */
    public const string SECTION = 'section';

    /** The query field that carries that table's cursor. */
    public const string SECTION_CURSOR = 'sectionCursor';

    /** What Back says where the page was not opened from the list. */
    public const string BACK_TO = 'Plugins';

    /**
     * @param  IntegrationScreenResponses  $responses  A refused read as a page.
     * @param  AdminFeedback  $feedback  What the last form's call said.
     * @param  RefusalsForPeople  $refusals  A refused list of faults as the page shows it.
     * @param  CurrentPerson  $permissions  Which forms to offer.
     * @param  IdempotencyKeys  $keys  The test's idempotency key.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  ListRegistry  $lists  The list of the plugin's runs, whose address each run's link carries.
     * @param  ListBars  $bars  That list's address.
     * @param  TransportDestinations  $destinations  A message transport's channels, every page of them.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private IntegrationScreenResponses $responses,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private CurrentPerson $permissions,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Stepping $stepping,
        private ListRegistry $lists,
        private ListBars $bars,
        private TransportDestinations $destinations,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from, the faults' `cursor`, and
     *                            the runs' `runState`, `type` and `runsCursor`, in its query.
     * @param  string  $pluginId  The installed plugin's id.
     */
    public function __invoke(Request $request, string $pluginId): View|Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->permissions->token();
        $askedPlugin = $this->pool->readPlugin($pluginId);
        $pagedKey = FormInput::query($request, self::SECTION);
        $pagedCursor = FormInput::query($request, self::SECTION_CURSOR);
        // A later page of one of the plugin's own tables is read beside the plugin, in the same round.
        $askedSection = $pagedKey !== null && $pagedCursor !== null && preg_match('/^[a-z][A-Za-z0-9]{0,39}$/', $pagedKey) === 1 ? $this->pool->readPluginSection($pluginId, $pagedKey, $pagedCursor) : null;
        $plugin = $askedPlugin->answer();
        if (! $plugin instanceof Plugin) {
            return $this->responses->unreadable($plugin, 'readPlugin', 'Plugin');
        }
        // The neighbors are read once the plugin is given, and only where the list of plugins opened it.
        $steps = $this->stepping->steps($request, InstalledPluginList::ROUTE, InstalledPluginList::OPERATION, $pluginId, 'admin.plugins.show', 'pluginId')
            ?? OpenedFrom::backAlone($request, $this->urls->route(InstalledPluginList::ROUTE), self::BACK_TO);
        $kept = OpenedFrom::kept($request);
        $settings = PluginPage::settings($plugin);
        $askedFaults = $settings === null ? null : $this->pool->listPluginFaults($pluginId, FormInput::query($request, 'cursor'), returnTotalSize: true);
        $importRuns = PluginPage::importRuns($plugin);
        $runState = ImportRunState::tryFrom(FormInput::query($request, PluginImportRunList::STATE) ?? '');
        $runType = ImportRunType::tryFrom(FormInput::query($request, PluginImportRunList::TYPE) ?? '');
        $askedRuns = $importRuns === null ? null : $this->pool->listImportRuns($pluginId, $runState, $runType, FormInput::query($request, 'runsCursor'), returnTotalSize: true);
        $accounting = $settings !== null && $plugin->capability === Capability::AccountingExporterInterface;
        $askedBalances = $accounting && $this->permissions->mayCall('listAccountingBalances') ? $this->pool->listAccountingBalances() : null;
        $askedTaskLists = $accounting ? $this->pool->listTaskLists(null, ShowHome::ONE_PAGE) : null;
        $faults = $askedFaults?->answer();
        $paged = $askedSection?->answer();
        $runs = $askedRuns?->answer();
        $balances = $askedBalances?->answer();
        $taskLists = $askedTaskLists?->answer();
        $runFilter = ['pluginId' => $pluginId, ...array_filter([PluginImportRunList::STATE => $runState?->value, PluginImportRunList::TYPE => $runType?->value]), ...$kept];
        $faultsAt = fn (?string $cursor): string => $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId, ...array_filter(['cursor' => $cursor]), ...$kept]);
        $changeable = $settings === null ? [] : array_values(array_filter($settings->settings, static fn (PluginSetting $setting): bool => $setting->changeable));
        $mayChange = $this->permissions->mayCall('changePluginSettings');

        return $this->views->make('admin.plugins.show', [
            'plugin' => $plugin,
            'settings' => $settings,
            'changeable' => $changeable,
            'steps' => $steps,
            'kept' => $kept,
            'types' => PluginPage::types($plugin),
            'problems' => PluginPage::problems($plugin),
            'facts' => PluginPage::facts($plugin),
            'own' => self::own($plugin, $paged instanceof PluginSection ? $paged : null),
            'opened' => PluginPage::opened($plugin),
            'actionKeys' => $this->actionKeys($request, $plugin),
            'actionDone' => $this->feedback->kept(InvokePluginAction::DONE)['message'] ?? null,
            'importRuns' => $importRuns,
            'destinations' => $this->destinations($plugin),
            'runs' => $runs instanceof ImportRunList ? $runs->items : [],
            'runsRefusal' => $runs instanceof Refusal ? $this->refusals->forPerson($runs, 'listImportRuns') : null,
            'runState' => $runState,
            'runType' => $runType,
            'runsPage' => $runs instanceof ImportRunList ? $runs : null,
            'runsFrom' => $importRuns === null ? [] : $this->runsFrom($pluginId, $runState, $runType, $kept),
            'firstRuns' => $this->urls->route('admin.plugins.show', $runFilter),
            'previousRuns' => $runs instanceof ImportRunList && $runs->previousCursor !== null ? $this->urls->route('admin.plugins.show', [...$runFilter, 'runsCursor' => $runs->previousCursor]) : null,
            'nextRuns' => $runs instanceof ImportRunList && $runs->nextCursor !== null ? $this->urls->route('admin.plugins.show', [...$runFilter, 'runsCursor' => $runs->nextCursor]) : null,
            'faults' => $faults instanceof PluginFaultList ? $faults->items : [],
            'faultsRefusal' => $faults instanceof Refusal ? $this->refusals->forPerson($faults, 'listPluginFaults') : null,
            'faultsPage' => $faults instanceof PluginFaultList ? $faults : null,
            'firstFaults' => $faultsAt(null),
            'previousFaults' => $faults instanceof PluginFaultList && $faults->previousCursor !== null ? $faultsAt($faults->previousCursor) : null,
            'nextFaults' => $faults instanceof PluginFaultList && $faults->nextCursor !== null ? $faultsAt($faults->nextCursor) : null,
            'connects' => $settings?->connected !== null,
            'returnUrl' => ConnectPlugin::returnUrl($this->urls, $pluginId),
            'accounting' => $accounting,
            'postingsToMend' => $taskLists instanceof TaskListList ? self::postingsToMend($taskLists) : null,
            'balances' => $balances instanceof AccountingBalanceLineList ? $balances->items : null,
            'balancesRefusal' => $balances instanceof Refusal ? $this->refusals->forPerson($balances, 'listAccountingBalances') : null,
            'fieldsOpen' => $mayChange,
            'saveWhyOff' => $mayChange ? null : NoPermission::WORDS,
            'formFaults' => FormFaults::fromSession($request->session()),
            'etag' => RecordTags::forForm($request, ChangePluginSettings::FORM, $plugin->etag),
            'testKey' => $this->keys->forForm($request, TestPlugin::FORM),
            'startRunKey' => $this->keys->forFormSentBack($request, StartImportRun::FORM),
            'refusal' => $this->feedback->refusal(),
            'notice' => $this->feedback->notice(),
        ]);
    }

    /**
     * What a run's link adds to its query: the address of the plugin's runs as this page shows them, with
     * where this page was opened from kept in it, so Back from the run leads to this page as it was opened,
     * its stepping included, and the run steps through this plugin's runs as they were filtered.
     *
     * @param  string  $pluginId  The plugin's id.
     * @param  ?ImportRunState  $runState  The status the runs are filtered by; null for every run.
     * @param  ?ImportRunType  $runType  The type the runs are filtered by; null for every run.
     * @param  array<string, string>  $kept  Where this page was opened from.
     * @return array<string, string>
     */
    private function runsFrom(string $pluginId, ?ImportRunState $runState, ?ImportRunType $runType, array $kept): array
    {
        $list = $this->lists->named(PluginImportRunList::ROUTE, PluginImportRunList::OPERATION);
        $from = $this->bars->from($list, ListReader::read($list, array_filter([PluginImportRunList::STATE => $runState?->value, PluginImportRunList::TYPE => $runType?->value]), [PluginImportRunList::PARAMETER => $pluginId]));
        if (! isset($from[ListUrl::FIELD]) || $kept === []) {
            return $from;
        }
        $url = $from[ListUrl::FIELD].(str_contains($from[ListUrl::FIELD], '?') ? '&' : '?').http_build_query($kept);

        return strlen($url) <= ListUrl::LENGTH ? [ListUrl::FIELD => $url] : $from;
    }

    /**
     * A message transport's channels a post may go to, as the page draws them: null where the plugin has no
     * such section; not shown where the person may not list them, and nothing is read; else the destinations
     * read page after page, whether the transport holds more, or the refusal of a read in the server's words.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     * @return ?array{shown: bool, rows: list<MessageDestination>, more: bool, refused: ?ShownRefusal}
     */
    private function destinations(Plugin $plugin): ?array
    {
        $section = PluginPage::destinations($plugin);
        if ($section === null) {
            return null;
        }
        if (! $this->permissions->mayCall('listDestinations')) {
            return ['shown' => false, 'rows' => [], 'more' => false, 'refused' => null];
        }
        $listed = $this->destinations->all($section->pluginId);

        return $listed instanceof Refusal
            ? ['shown' => true, 'rows' => [], 'more' => false, 'refused' => $this->refusals->forPerson($listed, 'listDestinations')]
            : ['shown' => true, 'rows' => $listed['items'], 'more' => $listed['more'], 'refused' => null];
    }

    /**
     * The sections the plugin describes, the table asked a later page of drawn at that page.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     * @param  ?PluginSection  $paged  The later page of one table, as readPluginSection answered it; null where none was asked or it was refused, when the table is drawn at its first page.
     * @return list<PluginSection>
     */
    private static function own(Plugin $plugin, ?PluginSection $paged): array
    {
        return array_map(static fn (PluginSection $section): PluginSection => $paged !== null && $paged->key === $section->key && $paged->table !== null ? $paged : $section, PluginPage::own($plugin));
    }

    /**
     * The idempotency key each of the plugin's actions sends, by its key: one of its own, so two presses of two
     * actions are two acts, and after a press whose outcome is not known, the one that was sent.
     *
     * @param  Request  $request  The request for the page.
     * @param  Plugin  $plugin  The plugin as the API answered it.
     * @return array<string, string>
     */
    private function actionKeys(Request $request, Plugin $plugin): array
    {
        $keys = [];
        foreach (PluginPage::own($plugin) as $section) {
            foreach ([...($section->actions->actions ?? []), ...($section->form === null ? [] : [$section->form->action])] as $action) {
                $keys[$action->key] = $this->keys->forForm($request, InvokePluginAction::form($action->key));
            }
        }

        return $keys;
    }

    /**
     * How many tasks of the list Accounting postings the person is given; null where they work no such list.
     *
     * @param  TaskListList  $taskLists  The person's task lists, as listTaskLists answers them.
     */
    private static function postingsToMend(TaskListList $taskLists): ?int
    {
        foreach ($taskLists->items as $taskList) {
            if ($taskList->key === TaskListKey::AccountingPostings) {
                return $taskList->count;
            }
        }

        return null;
    }
}
