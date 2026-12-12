<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicIdGenerator;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * readPluginNeighbors (docs/design.md ADM-1, INT-2, INT-15, R575, SEC-6): a plugin's place in the list of
 * installed plugins as the caller is given it, in name order under the list's own filters. The plugins on either
 * side are those beside it in that list, each named as the list names it and by nothing of its settings; a plugin
 * that is on whose files are missing is listed but is never a neighbor and is not counted, and its own place is
 * not found, as reading it is not; a caller shown only import sources steps through those alone and is refused
 * any other plugin as reading it refuses them; every caller the list answers steps through it, a personal token
 * and an integration key as a person holding the permissions does; every caller the list refuses is refused here
 * in the same words and counted the same.
 */
final class ReadPluginNeighborsTest extends PluginListsTestCase
{
    /** What a caller who may see plugins' settings holds. */
    private const array SETTINGS = [Permission::SystemPluginView, Permission::SystemPluginSettingView];

    public function test_a_plugin_whose_files_are_missing_is_listed_but_never_a_neighbor_and_no_neighbor_carries_a_setting(): void
    {
        $viewer = $this->signedIn($this->holding(self::SETTINGS));
        $mine = [
            $this->placed(settings: ['signingSecret' => 'neighbor-secret-value', 'fromName' => 'neighbor-plain-value']),
            $this->placed(state: PluginState::Off),
            $this->placed(),
        ];
        $gone = $this->placed();
        $this->removeFolderOf($gone);

        $listed = $this->walk($viewer, '');

        $this->assertContains($gone->id->value, array_column(array_filter($listed, static fn (array $item): bool => $item['filesMissing']), 'id'), 'The plugin whose files are missing is listed, marked.');
        $paged = array_values(array_filter($listed, static fn (array $item): bool => ! $item['filesMissing']));
        $this->assertStepsAs($viewer, '', $paged, $mine, 'a viewer of settings');
        foreach ($mine as $plugin) {
            $answer = (string) $this->neighborsOf($plugin, $viewer, '')->getContent();
            $this->assertStringNotContainsString($gone->id->value, $answer, 'A plugin whose files are missing is never a neighbor.');
            $this->assertStringNotContainsString('neighbor-secret-value', $answer, 'No neighbor carries a secret.');
            $this->assertStringNotContainsString('neighbor-plain-value', $answer, 'No neighbor carries a setting.');
        }
        $last = array_values(array_filter($paged, static fn (array $item): bool => in_array($item['id'], array_map(static fn (InstalledPlugin $plugin): string => $plugin->id->value, $mine), true)))[2];
        $placed = $this->callOperation('GET', '/api/v1/plugins/'.$last['id'].'/neighbors', headers: $viewer)->assertStatus(200);
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $placed->json()));
        $this->assertSame(['id', 'etag', 'name'], array_keys((array) $placed->json('previous')), 'A neighbor carries its id, its tag and its name, and nothing else.');
        foreach ([$gone->id->value, $this->app->make(PublicIdGenerator::class)->next()->value] as $id) {
            $read = $this->callOperation('GET', '/api/v1/plugins/'.$id, headers: $viewer);
            $place = $this->callOperation('GET', '/api/v1/plugins/'.$id.'/neighbors', headers: $viewer)->assertStatus(404);
            $this->assertSame([$read->status(), $read->json('error')], [$place->status(), $place->json('error')], 'Not found, as reading it is not.');
        }
    }

    public function test_a_caller_shown_only_import_sources_steps_through_those_and_is_refused_another_plugin_as_reading_it_refuses(): void
    {
        $importer = $this->signedIn($this->holding([Permission::SystemPluginView, Permission::SystemImportRunView]));
        $sources = [$this->source(), $this->source()];
        $transport = $this->placed();

        $listed = $this->walk($importer, '');

        $this->assertNotContains($transport->id->value, array_column($listed, 'id'), 'The list holds no plugin the caller may be shown nothing of.');
        $this->assertStepsAs($importer, '', $listed, $sources, 'a caller shown import sources');
        $read = $this->callOperation('GET', '/api/v1/plugins/'.$transport->id->value, headers: $importer)->assertStatus(403);
        $before = $this->refusalsCounted();
        $place = $this->neighborsOf($transport, $importer, '')->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.pluginSetting.view');
        $this->assertSame($read->json('error'), $place->json('error'), 'Refused as reading the plugin refuses it.');
        $this->assertSame(1, $this->refusalsCounted() - $before, 'Counted as a refusal.');
        $byState = $this->neighborsOf($sources[0], $importer, '?state=inUse')->assertStatus(200);
        $this->assertSame([null, null, null, $this->walkedTotal($importer, '&state=inUse'), false], [$byState->json('previous'), $byState->json('next'), $byState->json('place'), $byState->json('totalSize'), $byState->json('inList')], 'A list of one state holds no plugin whose settings the caller may not see, as the list does not.');
    }

    public function test_the_lists_filters_keep_the_same_plugins_and_one_they_leave_out_has_no_place_and_the_read_takes_no_page(): void
    {
        $viewer = $this->signedIn($this->holding(self::SETTINGS));
        $on = $this->placed();
        $off = $this->placed(state: PluginState::Off);
        $source = $this->source();

        $this->assertStepsAs($viewer, '?state=off', $this->walk($viewer, '&state=off'), [$off], 'kept to plugins that are off');
        $this->assertStepsAs($viewer, '?capability=importSourceInterface', $this->walk($viewer, '&capability=importSourceInterface'), [$source], 'kept to import sources');
        $left = $this->neighborsOf($on, $viewer, '?state=off')->assertStatus(200);

        $this->assertSame([null, null, null, $this->walkedTotal($viewer, '&state=off'), false], [$left->json('previous'), $left->json('next'), $left->json('place'), $left->json('totalSize'), $left->json('inList')], 'A plugin the filter leaves out has no place.');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true', 'state' => 'closing'] as $field => $value) {
            $this->neighborsOf($on, $viewer, "?{$field}={$value}")->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    public function test_every_type_of_caller_the_list_answers_steps_through_it_and_every_caller_it_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $plugin = $this->placed();
        foreach ($this->answeredCallers(self::SETTINGS) as $who => $headers) {
            $this->assertStepsAs($headers, '', $this->walk($headers, ''), [$plugin], $who);
        }

        foreach ($this->refusedCallers(self::SETTINGS) as $who => [$headers, $status]) {
            $before = $this->refusalsCounted();
            $listed = $this->callOperation('GET', '/api/v1/plugins', headers: $headers)->assertStatus($status);
            $countedByList = $this->refusalsCounted() - $before;
            $placed = $this->neighborsOf($plugin, $headers, '')->assertStatus($status);

            $this->assertSame($listed->json('error'), $placed->json('error'), "{$who}: refused as the list refuses them.");
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
            $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");
        }
    }

    /**
     * Hold each of some plugins to its place in the list as walked: the plugins on either side, each named as
     * the list names it, its place, the list's total, and an answer that is not stored.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $query  The list's filters, as the read is given them.
     * @param  list<array{id: string, name: string, filesMissing: bool}>  $paged  The list as walked, without the plugins that have no page.
     * @param  list<InstalledPlugin>  $plugins  The plugins to place.
     * @param  string  $case  The case, for a failure.
     */
    private function assertStepsAs(array $headers, string $query, array $paged, array $plugins, string $case): void
    {
        $ids = array_column($paged, 'id');
        foreach ($plugins as $plugin) {
            $at = array_search($plugin->id->value, $ids, true);
            $this->assertIsInt($at, "{$case}: {$plugin->name()} is listed.");
            $placed = $this->neighborsOf($plugin, $headers, $query)->assertStatus(200);
            $this->assertSame([$paged[$at - 1]['id'] ?? null, $paged[$at - 1]['name'] ?? null], [$placed->json('previous.id'), $placed->json('previous.name')], "{$case}: before {$plugin->name()}.");
            $this->assertSame([$paged[$at + 1]['id'] ?? null, $paged[$at + 1]['name'] ?? null], [$placed->json('next.id'), $placed->json('next.name')], "{$case}: after {$plugin->name()}.");
            $this->assertSame([$at + 1, count($paged), true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$plugin->name()}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }
    }

    /**
     * Walk the whole list as the caller is given it, a hundred to a page.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $filters  The list's filters, each after an ampersand.
     * @return list<array{id: string, name: string, filesMissing: bool}> Each plugin listed, in order.
     */
    private function walk(array $headers, string $filters): array
    {
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/plugins?limit=100'.$filters.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $item = (array) $item;
                $walked[] = ['id' => (string) $item['id'], 'name' => (string) $item['name'], 'filesMissing' => (bool) $item['filesMissing']];
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return $walked;
    }

    /**
     * How many plugins the list holds for the caller that have a page.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $filters  The list's filters, each after an ampersand.
     */
    private function walkedTotal(array $headers, string $filters): int
    {
        return count(array_filter($this->walk($headers, $filters), static fn (array $item): bool => ! $item['filesMissing']));
    }

    /**
     * Take a plugin's folder away, as a server updated without it would, and read the folders again.
     *
     * @param  InstalledPlugin  $plugin  The plugin, which is on.
     */
    private function removeFolderOf(InstalledPlugin $plugin): void
    {
        $folder = $this->folders->root.'/'.$plugin->name();
        foreach (array_diff(scandir($folder) ?: [], ['.', '..']) as $file) {
            unlink($folder.'/'.$file);
        }
        rmdir($folder);
        $this->readFolders();
    }

    /**
     * A plugin's place.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $query  The query, from its question mark, or nothing.
     * @return TestResponse<Response>
     */
    private function neighborsOf(InstalledPlugin $plugin, array $headers, string $query): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value.'/neighbors'.$query, headers: $headers);
    }
}
