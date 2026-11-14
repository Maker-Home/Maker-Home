<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\SettingsReader;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Tests\Support\StaticSettings;

/**
 * The security contact at `/.well-known/security.txt` (docs/design.md SEC-31, RFC 9116): public, made
 * from the setting each time it is read, with an expiry a month ahead, and not found while no contact is
 * set.
 */
final class SecurityContactFileTest extends SystemTestCase
{
    public function test_the_contact_is_published_with_an_expiry_ahead_of_the_moment_it_is_read(): void
    {
        $this->contact('security@example.org');
        $now = CarbonImmutable::now()->utc()->startOfSecond();
        $this->travelTo($now);

        $response = $this->get('/.well-known/security.txt');

        $response->assertStatus(200);
        $this->assertSame('text/plain; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame("Contact: mailto:security@example.org\nExpires: ".$now->addDays(30)->format('Y-m-d\TH:i:s\Z')."\n", $response->getContent());
    }

    public function test_an_https_contact_is_published_as_it_is(): void
    {
        $this->contact('https://example.org/report');

        $this->assertStringStartsWith("Contact: https://example.org/report\n", (string) $this->get('/.well-known/security.txt')->assertStatus(200)->getContent());
    }

    public function test_with_no_contact_set_nothing_is_published(): void
    {
        $this->contact('');

        $response = $this->get('/.well-known/security.txt');

        $response->assertStatus(404);
        $this->assertStringNotContainsString('Contact:', (string) $response->getContent());
    }

    /**
     * Read the settings with one security contact, and every other setting at its default.
     *
     * @param  string  $contact  The contact.
     */
    private function contact(string $contact): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->app->instance(SettingsReader::class, new StaticSettings([...$values, SystemSettings::SECURITY_CONTACT => $contact]));
    }
}
