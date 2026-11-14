<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\SettingsReader;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Tests\Support\StaticSettings;

/**
 * The operation readOrganization (docs/design.md OPS-9, SEC-31): public, and all of it settings, whose
 * defaults name nobody; the security contact as its file's Contact line gives it.
 */
final class ReadOrganizationTest extends SystemTestCase
{
    public function test_it_answers_what_the_settings_say(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->app->instance(SettingsReader::class, new StaticSettings([
            ...$values,
            SystemSettings::ORGANIZATION_NAME => 'A Sample Workshop',
            SystemSettings::ORGANIZATION_TIME_ZONE => 'America/Chicago',
            SystemSettings::ORGANIZATION_CURRENCY => 'CAD',
            SystemSettings::SECURITY_CONTACT => 'security@example.org',
        ]));

        $response = $this->callOperation('GET', '/api/v1/organization');

        $response->assertStatus(200)->assertExactJson(['name' => 'A Sample Workshop', 'timeZone' => 'America/Chicago', 'currency' => 'CAD', 'securityContact' => 'mailto:security@example.org']);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_with_no_security_contact_set_it_says_none(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->app->instance(SettingsReader::class, new StaticSettings([...$values, SystemSettings::SECURITY_CONTACT => '']));

        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->assertJsonPath('securityContact', null);
    }

    public function test_a_fresh_install_starts_neutral(): void
    {
        $declarations = $this->app->make(SettingDeclarations::class);

        $this->assertSame('Organization name', $declarations->find(SystemSettings::ORGANIZATION_NAME)?->default);
        $this->assertSame('Etc/UTC', $declarations->find(SystemSettings::ORGANIZATION_TIME_ZONE)?->default);
        $this->assertSame('XXX', $declarations->find(SystemSettings::ORGANIZATION_CURRENCY)?->default);
    }
}
