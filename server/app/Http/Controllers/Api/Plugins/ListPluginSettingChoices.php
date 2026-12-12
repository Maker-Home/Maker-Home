<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Plugins;

use App\Contracts\Capabilities\SettingChoice;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Plugins\ListPluginSettingChoicesRequest;
use App\Http\Resources\Plugins\PluginSettingChoice;
use App\Services\Integrations\PluginConnections;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * List what a plugin's setting may be picked as (docs/design.md INT-17): one of the plugin's lists, which
 * it reads from its company when asked, such as the accounts of the books, filtered by words in the name.
 * The page that draws a setting of type choice, or a field of a choice map, calls it with the list the
 * setting names. Read whole from the company, in its order, and paged by the shared pager. A list the
 * plugin's manifest names on no setting is refused.
 */
final readonly class ListPluginSettingChoices
{
    /**
     * @param  PluginRegistry  $registry  Hands out the plugin's lists.
     * @param  PluginConnections  $connections  Holds the connection lock while the company is asked.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private PluginRegistry $registry,
        private PluginConnections $connections,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the choices.
     *
     * @param  ListPluginSettingChoicesRequest  $request  The list, the words and the page.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return Page<PluginSettingChoice>|Refusal A refusal with code `notFound` for a list the plugin does not
     *                                           name; `unavailable` when its company cannot be asked now.
     */
    public function __invoke(ListPluginSettingChoicesRequest $request, InstalledPlugin $pluginId): Page|Refusal
    {
        $list = $request->list();
        $named = false;
        foreach ($pluginId->manifest->settings as $setting) {
            $named = $named || $setting->list === $list;
            foreach ($setting->fields as $field) {
                $named = $named || $field->list === $list;
            }
        }
        if (! $named) {
            return new Refusal(RefusalCode::NotFound, 'This plugin has no such list.', 'No setting of the plugin\'s manifest names the list.', ['list' => 'No setting names this list.']);
        }
        $choices = $this->registry->settingOptions($pluginId);
        if ($choices instanceof Refusal) {
            return $choices;
        }
        $search = $request->search();
        $all = $this->connections->underLock($pluginId, static fn (): array|Refusal => $choices->listOptions($list, $search));
        if ($all instanceof Refusal) {
            return $all;
        }
        $sliced = $this->pager->slice($all, $request->page(), static fn (SettingChoice $choice): string => $choice->id, boundTo: 'pluginSettingChoices:'.$pluginId->id->value.':'.$list);
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems(array_map(PluginSettingChoice::of(...), $sliced->items));
    }
}
