<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Contracts\People\PersonAges;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Areas\Areas;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Tools\Tools;
use App\Support\ActedBy;
use App\Support\EventGround\AgeLineSettings;
use App\Support\People\PeopleSettings;
use App\Support\SettingDeclarations;
use Tests\Support\StaticSettings;

/**
 * Each band's default line on a new tool and a new area (docs/design.md AGE-3, PRM-13): a tool or an area
 * made starts with each band's default as its own line, a band with none alone; a default whose age starts
 * no band is not copied; a default changed later changes nothing already made; and with no defaults every
 * band starts alone.
 */
final class AgeLineDefaultsTest extends AreasTestCase
{
    private StaticSettings $settings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->settings->set(PeopleSettings::AGE_BANDS, [0, 16, 18]);
        $this->app->instance(SettingsReader::class, $this->settings);
        foreach ([PersonAges::class, Tools::class, Areas::class] as $made) {
            $this->app->forgetInstance($made);
        }
    }

    public function test_with_no_defaults_a_new_tool_and_area_start_with_every_band_alone(): void
    {
        $as = $this->systemAdmin();
        $area = $this->area($as);
        $tool = $this->tool($as, $area);

        $this->assertSame(['alone', 'alone', 'alone'], $this->lines($as, 'areas/'.$area));
        $this->assertSame(['alone', 'alone', 'alone'], $this->lines($as, 'tools/'.$tool));
    }

    public function test_a_new_tool_and_area_start_with_each_bands_default_as_their_own_line(): void
    {
        $as = $this->systemAdmin();
        $this->settings->set(AgeLineSettings::DEFAULT_LINES, [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 18, 'line' => 'alone'], ['fromAge' => 12, 'line' => 'withGuardian']]);

        $area = $this->area($as);
        $tool = $this->tool($as);

        foreach (['areas/'.$area, 'tools/'.$tool] as $path) {
            $this->assertSame(['notAtAll', 'alone', 'alone'], $this->lines($as, $path), $path.': the band from 0 takes its default, the band from 16 has none, and 12 starts no band.');
        }
    }

    public function test_a_default_changed_later_changes_no_tool_or_area_already_made(): void
    {
        $as = $this->systemAdmin();
        $this->settings->set(AgeLineSettings::DEFAULT_LINES, [['fromAge' => 16, 'line' => 'withGuardian']]);
        $area = $this->area($as);
        $tool = $this->tool($as);

        $this->settings->set(AgeLineSettings::DEFAULT_LINES, [['fromAge' => 0, 'line' => 'notAtAll']]);

        $this->assertSame(['alone', 'withGuardian', 'alone'], $this->lines($as, 'areas/'.$area));
        $this->assertSame(['alone', 'withGuardian', 'alone'], $this->lines($as, 'tools/'.$tool));
    }

    public function test_lines_set_from_the_tag_a_new_tool_or_area_was_answered_with_are_taken(): void
    {
        $as = $this->systemAdmin();
        $this->settings->set(AgeLineSettings::DEFAULT_LINES, [['fromAge' => 0, 'line' => 'notAtAll']]);

        foreach (['areas' => ['parentId' => null], 'tools' => ['areaId' => null]] as $type => $fields) {
            $made = $this->callOperation('POST', '/api/v1/'.$type, ['name' => 'Made '.$this->ids->next()->value, ...$fields], $as)->assertStatus(201);
            $path = $type.'/'.(string) $made->json('id');
            $this->assertSame(['notAtAll', 'alone', 'alone'], array_map(strval(...), array_column((array) $made->json('ageLines'), 'line')), $path.': the answer of making it carries the copied line.');

            $this->callOperation('PUT', '/api/v1/'.$path.'/ageLines', ['ageLines' => [['fromAge' => 16, 'line' => 'withGuardian']]], [...$as, 'If-Match' => (string) $made->json('etag')])->assertStatus(200);
            $this->assertSame(['alone', 'withGuardian', 'alone'], $this->lines($as, $path), $path.': the lines sent replace the copied ones.');
        }
    }

    /**
     * The headers of a person signed in who holds the starting role that carries global admin.
     *
     * @return array<string, string>
     */
    private function systemAdmin(): array
    {
        $signedIn = $this->callers->admin();
        $role = $this->app->make(RoleService::class)->firstCarrying(Permission::SystemGlobalAdmin);
        $this->assertInstanceOf(Role::class, $role);
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($signedIn['person'], $role, null, ActedBy::system()));

        return $signedIn['headers'];
    }

    /**
     * Each band's own line of a tool or an area, youngest first, as its read answers it.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $path  `tools/<id>` or `areas/<id>`.
     * @return list<string>
     */
    private function lines(array $as, string $path): array
    {
        return array_map(strval(...), array_column((array) $this->callOperation('GET', '/api/v1/'.$path, headers: $as)->assertStatus(200)->json('ageLines'), 'line'));
    }
}
