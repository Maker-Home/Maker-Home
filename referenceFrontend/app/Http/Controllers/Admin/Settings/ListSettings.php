<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\Setting;
use App\ApiClient\SettingList as Settings;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\SettingReferences;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\SettingWords;
use App\Support\Kit\FilterBox;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/settings`: every setting of the system on one page (listSettings, read page after page,
 * docs/design.md OPS-9, OPS-16), under what the organization calls itself and how it counts time and
 * money (readOrganization), with its logo and the form that sets or removes it (OPS-9,
 * {@see SetOrganizationLogo}), drawn disabled for a person who may not change the settings.
 *
 * The settings stand in groups, the groups of the admin menu, in the menu's order, each a card headed with
 * the group's name, its settings in the order of their names in words ({@see SettingWords::menuGroup()}).
 * A search over them, the kit's filter box, keeps those whose name or key holds every word typed, as the
 * person types; the search sent with script off (`search`) draws hidden every setting it drops, and every
 * group with none left. A secret shows only whether it is set. A setting whose value is a plugin's id shows
 * the plugin's name, read once for the page (listPlugins), and one whose value is a destination shows the
 * destination's name beside its id where its transport lists it (listDestinations); either shows the id
 * alone where the person may not read the name. Each setting opens its own page, where it is changed, with
 * the list's address ({@see SettingList}), so the page steps through the list.
 */
final readonly class ListSettings
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $time  The organization, and its time zone.
     * @param  AdminFeedback  $feedback  What the page before left.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  Session  $session  What the logo's form left.
     * @param  ListRegistry  $lists  The list's declaration.
     * @param  ListBars  $bars  The list's address, which each row's link carries.
     * @param  SettingReferences  $references  The names of the plugins and destinations the values name.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $time,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private CurrentPerson $access,
        private Session $session,
        private ListRegistry $lists,
        private ListBars $bars,
        private SettingReferences $references,
    ) {}

    /** The page of settings asked for, as large as a list gives. */
    private const int PAGE_SIZE = 200;

    /** The most pages read: a thousand settings. */
    private const int MOST_PAGES = 5;

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the search sent with script off in its query.
     */
    public function __invoke(Request $request): Response
    {
        $declared = $this->lists->named(SettingList::ROUTE, SettingList::OPERATION);
        $query = ListReader::read($declared, $request->query->all());
        $search = FilterBox::searchOf($request->query(FilterBox::FIELD));
        $this->access->token();
        $settings = $this->every();
        $refused = $settings instanceof Refusal ? $this->refusals->forPerson($settings, 'listSettings') : null;
        $faults = FormFaults::fromSession($this->session);
        $groups = $settings instanceof Refusal ? [] : $this->groups($settings, $search);

        return new Response($this->views->make('admin.settings.index', [
            'groups' => $groups,
            'listRefusal' => $refused,
            'search' => $search,
            'noMatch' => $groups !== [] && array_filter($groups, static fn (array $group): bool => $group['kept']) === [],
            'from' => $this->bars->from($declared, $query),
            'organization' => $this->time->organization(),
            'zone' => $this->time->zone(),
            'mayUploadLogo' => $this->access->mayCall('setOrganizationLogo'),
            'done' => $this->feedback->notice(),
            'faults' => $faults,
            'refusal' => $faults->pageRefusal(),
        ])->render(), $refused === null ? 200 : AdminResponses::statusOf($refused));
    }

    /**
     * Every setting, page after page, up to {@see MOST_PAGES} pages.
     *
     * @return list<Setting>|Refusal The refusal of the first page that is refused.
     */
    private function every(): array|Refusal
    {
        $settings = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $listed = $this->pool->listSettings(cursor: $cursor, limit: self::PAGE_SIZE)->answer();
            if (! $listed instanceof Settings) {
                return $listed;
            }
            $settings = [...$settings, ...$listed->items];
            $cursor = $listed->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $settings;
    }

    /**
     * The settings in their groups, in the menu's order, each group's settings by their names in words:
     * each with its name, its line, what its value is shown as where it is an id that has a name, its words
     * for the search, and whether the search keeps it; and each group whether it keeps any.
     *
     * @param  list<Setting>  $settings  Every setting.
     * @param  string  $search  The search sent; empty keeps every setting.
     * @return list<array{key: string, title: string, kept: bool, rows: list<array{setting: Setting, name: string, hint: ?string, shownAs: ?string, text: string, kept: bool}>}>
     */
    private function groups(array $settings, string $search): array
    {
        $named = array_filter($settings, static fn (Setting $setting): bool => $setting->pluginCapability !== null || $setting->transportSetting !== null);
        $plugins = $named === [] ? null : $this->references->plugins();
        $values = [];
        foreach ($settings as $setting) {
            $values[$setting->key] = is_string($setting->value) ? $setting->value : '';
        }
        $destinations = [];
        $groups = [];
        foreach ($settings as $setting) {
            $transport = $setting->transportSetting === null ? null : ($values[$setting->transportSetting] ?? '');
            if ($transport !== null && ! array_key_exists($transport, $destinations)) {
                $destinations[$transport] = $this->references->destinations($transport);
            }
            $group = SettingWords::menuGroup($setting->group);
            $name = SettingWords::name($setting->key);
            $text = $name.' '.$setting->key;
            $groups[$group->value] ??= ['group' => $group, 'rows' => []];
            $groups[$group->value]['rows'][] = [
                'setting' => $setting,
                'name' => $name,
                'hint' => SettingWords::hint($setting->key),
                'shownAs' => SettingReferences::shownAs($setting, $plugins, $transport === null ? null : $destinations[$transport]),
                'text' => $text,
                'kept' => FilterBox::keeps($text, $search),
            ];
        }
        usort($groups, static fn (array $one, array $other): int => $one['group']->order() <=> $other['group']->order());

        return array_map(static function (array $group): array {
            $rows = $group['rows'];
            usort($rows, static fn (array $one, array $other): int => strcasecmp($one['name'], $other['name']));

            return [
                'key' => $group['group']->value,
                'title' => (string) $group['group']->label(),
                'kept' => array_filter($rows, static fn (array $row): bool => $row['kept']) !== [],
                'rows' => $rows,
            ];
        }, $groups);
    }
}
