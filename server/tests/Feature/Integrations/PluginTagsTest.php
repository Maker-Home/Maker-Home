<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\Permission;
use App\Http\Middleware\RequireIfMatch;
use App\Support\Api\EntityTagHeader;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\Imports\HeldImportSource;

/**
 * The writes of a plugin take its tag (docs/design.md API-26, INT-4, INT-15), the clock stopped: changing its
 * settings and switching it on or off are each refused without the tag, and from a tag another admin's change of
 * a setting moved past, with nothing written and no audit entry, and taken from the current one, answering the
 * plugin's page with its new tag. A caller who may change its settings and not open its page drew no tag and is
 * asked none. A write answers the page as its read gives it, the lines a plugin says of itself and an import
 * source's runs among them, so a second save sent from the tag the first answered is taken with no read between.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class PluginTagsTest extends IntegrationsTestCase
{
    use GuardedWrites;

    /** What an admin who opens a plugin's page and keeps it holds. */
    private const array KEEPER = [Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView, Permission::SystemPluginSettingEdit, Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest];

    public function test_each_write_of_a_plugin_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [$adminId, $as] = $this->person(self::KEEPER);
        $record = function () use ($adminId): string {
            $plugin = $this->enable($this->placePlugin());
            $this->permissions->reach($adminId, $plugin->id);

            return '/api/v1/plugins/'.$plugin->id->value;
        };
        $meanwhile = function (string $read) use ($as): void {
            $this->callOperationFromRead('PATCH', $read.'/settings', ['settings' => ['fromName' => 'Desk '.bin2hex(random_bytes(3))]], $as)->assertStatus(200);
        };
        $stored = static function (string $read): array {
            $row = DB::table('plugins')->where('public_id', basename($read))->first();

            return [(array) $row, DB::table('plugin_settings')->where('plugin_id', $row?->id)->orderBy('id')->get()->map(static fn (object $setting): array => (array) $setting)->all()];
        };
        $writes = [
            'changePluginSettings' => ['record' => $record, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read.'/settings', ['settings' => ['fromName' => 'Front desk']], $headers), 'meanwhile' => $meanwhile, 'stored' => $stored],
            'changePluginState' => ['record' => $record, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/state', ['state' => 'off'], $headers), 'meanwhile' => $meanwhile, 'stored' => $stored],
        ];

        $this->assertRefusedWithoutTag($writes, $as);
        $this->assertStaleRefusedAndCurrentTaken($writes, $as);
    }

    public function test_a_plugin_that_says_what_it_is_and_an_import_source_each_save_twice_from_the_tag_their_last_save_answered(): void
    {
        [$adminId, $as] = $this->person([...self::KEEPER, Permission::SystemImportRunView]);
        $reporter = $this->enable($this->placePlugin(['abilities' => ['carriesEmail', 'reportsFacts']]));
        $source = $this->enable($this->placePlugin([
            'capability' => 'importSourceInterface',
            'contractVersion' => '1',
            'class' => HeldImportSource::class,
            'abilities' => ['readsPeople'],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]));
        $saves = [
            'facts' => [$reporter, 'PATCH', '/settings', ['settings' => ['fromName' => 'Front desk']], ['settings' => ['fromName' => 'Back desk']]],
            'importRuns' => [$source, 'PUT', '/state', ['state' => 'off'], ['state' => 'inUse']],
        ];

        foreach ($saves as $section => [$plugin, $method, $write, $first, $second]) {
            $this->permissions->reach($adminId, $plugin->id);
            $read = '/api/v1/plugins/'.$plugin->id->value;
            $drawn = $this->withTagOf($read, $as);

            $once = $this->callOperation($method, $read.$write, $first, $drawn)->assertStatus(200);
            $answered = [...$as, RequireIfMatch::HEADER => (string) $once->headers->get(EntityTagHeader::HEADER)];
            $twice = $this->callOperation($method, $read.$write, $second, $answered);
            $stale = $this->callOperation($method, $read.$write, $first, $answered);

            $this->assertContains($section, array_column((array) $once->json('sections'), 'type'), "{$section}: the write answers the whole page");
            $twice->assertStatus(200);
            $this->assertSame($this->callOperation('GET', $read, headers: $as)->json('etag'), $twice->json('etag'), "{$section}: the write answers the tag the read gives");
            $this->assertSame([412, 'changedSinceRead'], [$stale->getStatusCode(), $stale->json('error.code')], "{$section}: a stale tag is still refused");
        }
    }

    public function test_a_caller_who_may_change_the_settings_and_not_open_the_page_is_asked_no_tag(): void
    {
        [$keeperId, $keeper] = $this->person(self::KEEPER);
        [$blindId, $blind] = $this->person([Permission::SystemPluginSettingEdit]);
        $write = [
            'record' => function () use ($keeperId, $blindId): string {
                $plugin = $this->enable($this->placePlugin());
                $this->permissions->reach($keeperId, $plugin->id);
                $this->permissions->reach($blindId, $plugin->id);

                return '/api/v1/plugins/'.$plugin->id->value;
            },
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read.'/settings', ['settings' => ['fromName' => 'Front desk']], $headers),
            'meanwhile' => function (string $read) use ($keeper): void {
                $this->callOperationFromRead('PATCH', $read.'/settings', ['settings' => ['fromName' => 'Desk '.bin2hex(random_bytes(3))]], $keeper)->assertStatus(200);
            },
            'stored' => static fn (string $read): mixed => null,
        ];

        $this->assertTakenWithoutReading($write, $blind, $keeper);
    }
}
