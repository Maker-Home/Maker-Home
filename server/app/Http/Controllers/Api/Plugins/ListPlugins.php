<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Plugins;

use App\Http\Requests\Plugins\ListPluginsRequest;
use App\Http\Resources\Plugins\Plugin;
use App\Http\Resources\Plugins\PluginAnswers;
use App\Http\Resources\Plugins\PluginList;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;

/**
 * List the installed plugins (docs/design.md INT-2, ADM-4, R575, SEC-6): every plugin whose folder is in
 * place and of which the caller may be shown something, each with the sections of its page the caller
 * may be shown but its lines, in name order, one capability's or one state's when asked. A plugin's
 * state is a part of its settings, so a list asked for one state holds only plugins whose settings the
 * caller may see. The list is the folders, so it is paged by the name it stopped at, sealed as every
 * cursor is.
 */
final readonly class ListPlugins
{
    /**
     * @param  PluginRegistry  $registry  The installed plugins.
     * @param  PluginAnswers  $answers  Makes each answer.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(
        private PluginRegistry $registry,
        private PluginAnswers $answers,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the plugins.
     *
     * @param  ListPluginsRequest  $request  The filters and the page.
     * @return PluginList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListPluginsRequest $request): PluginList|Refusal
    {
        $page = $request->page();
        $after = null;
        if ($page->cursor !== null) {
            $after = $this->pager->open($page->cursor)?->parameter('name');
            if (! is_string($after)) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave.']);
            }
        }
        $capability = $request->capability()?->capability();
        $state = $request->state();
        $matching = $this->answers->many(array_values(array_filter(
            $this->registry->installed(),
            static fn (InstalledPlugin $plugin): bool => ($capability === null || $plugin->manifest->capability === $capability)
                && ($state === null || $plugin->state === $state)
                && ($after === null || strcmp($plugin->name(), $after) > 0),
        )), Caller::of($request), $state !== null);
        $items = array_slice($matching, 0, $page->limit);
        $last = end($items);
        $nextCursor = count($matching) > $page->limit && $last instanceof Plugin
            ? $this->pager->seal(new Cursor(['name' => $last->name]))
            : null;

        return new PluginList($items, $nextCursor);
    }
}
