<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\SettingsReader;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Tests\Support\StaticSettings;

/**
 * The operation readOrganization (docs/design.md OPS-9, SEC-31, SEC-62): public, and all of it settings,
 * whose defaults name nobody; the security contact as its file's Contact line gives it; the headline of
 * the public home and the line under it, empty while unset; the same answer to every caller.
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
            SystemSettings::ORGANIZATION_HEADLINE => 'A sample headline',
            SystemSettings::ORGANIZATION_INTRODUCTION => 'A sample line under it.',
        ]));

        $response = $this->callOperation('GET', '/api/v1/organization');

        $response->assertStatus(200)->assertExactJson([
            'name' => 'A Sample Workshop', 'timeZone' => 'America/Chicago', 'currency' => 'CAD', 'securityContact' => 'mailto:security@example.org',
            'headline' => 'A sample headline', 'introduction' => 'A sample line under it.',
        ]);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_with_no_headline_or_introduction_set_both_read_empty(): void
    {
        $this->app->instance(SettingsReader::class, new StaticSettings($this->defaults()));

        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)
            ->assertJsonPath('headline', '')->assertJsonPath('introduction', '');
    }

    public function test_a_person_signed_in_is_answered_the_same_as_a_visitor(): void
    {
        $this->app->instance(SettingsReader::class, new StaticSettings([
            ...$this->defaults(),
            SystemSettings::ORGANIZATION_HEADLINE => 'A sample headline',
            SystemSettings::ORGANIZATION_INTRODUCTION => 'A sample line under it.',
        ]));
        [, $as] = $this->person();

        $visitor = $this->callOperation('GET', '/api/v1/organization');
        $signedIn = $this->callOperation('GET', '/api/v1/organization', headers: $as);

        $visitor->assertStatus(200);
        $signedIn->assertStatus(200);
        $this->assertSame($visitor->json(), $signedIn->json());
        $this->assertSame('A sample headline', $signedIn->json('headline'));
        $this->assertSame('no-store', $signedIn->headers->get('Cache-Control'));
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        $this->callOperation('GET', '/api/v1/organization?headline=other')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['headline']]]);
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
        $this->assertSame('', $declarations->find(SystemSettings::ORGANIZATION_HEADLINE)?->default);
        $this->assertSame('', $declarations->find(SystemSettings::ORGANIZATION_INTRODUCTION)?->default);
    }

    /**
     * Every declared setting at its default.
     *
     * @return array<string, string|int|bool|array<array-key, mixed>>
     */
    private function defaults(): array
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }

        return $values;
    }
}
