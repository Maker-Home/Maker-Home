<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RateLimitClass;
use App\Http\Controllers\System\SpecificationPage;
use App\Services\Contract\ContractFiles;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SettingDeclarations;
use Tests\Support\StaticSettings;

/**
 * The published specification (docs/design.md API-9): the operation readSpecification answers anyone
 * with the committed contract itself, as JSON, and the page at /specification shows it to a person with
 * no script at all and nothing from another host, with each operation's fields, statuses and the
 * catalogues, counted as public reading.
 */
final class ReadSpecificationTest extends SystemTestCase
{
    public function test_the_operation_answers_the_contract_itself_as_json(): void
    {
        $response = $this->callOperation('GET', '/api/v1/specification');

        $response->assertStatus(200);
        $this->assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'));
        $this->assertSame(ContractFiles::read($this->app->make(ContractFiles::class)->contractPath()), json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame(file_get_contents($this->app->make(ContractFiles::class)->contractPath()), $response->getContent(), 'The answer is the committed file byte for byte.');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_the_page_shows_every_operation_and_runs_no_script(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());

        $response = $this->get('/specification');

        $response->assertStatus(200);
        $page = (string) $response->getContent();
        $this->assertSame(SpecificationPage::POLICY, $response->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('<script', $page);
        $this->assertStringNotContainsString('style=', $page);
        $this->assertStringNotContainsString('<link', $page);
        /** @var array<string, array<string, mixed>> $paths */
        $paths = $contract['paths'];
        foreach ($paths as $item) {
            foreach ($item as $operation) {
                if (is_array($operation) && is_string($operation['operationId'] ?? null)) {
                    $this->assertStringContainsString('id="operation-'.$operation['operationId'].'"', $page);
                }
            }
        }
    }

    public function test_the_page_shows_an_operations_fields_statuses_and_the_catalogues(): void
    {
        $page = (string) $this->get('/specification')->assertStatus(200)->getContent();

        $start = strpos($page, 'id="operation-setSetting"');
        $this->assertNotFalse($start);
        $setSetting = substr($page, $start, (int) strpos($page, '</article>', $start) - $start);
        $this->assertStringContainsString('<code>settingKey (path)</code>', $setSetting);
        $this->assertStringContainsString('<code>secret</code>', $setSetting);
        $this->assertStringContainsString('<code>isSet</code>', $setSetting);
        $this->assertStringContainsString('<code>updatedAt</code>', $setSetting);
        $this->assertStringContainsString('malformed', $setSetting);
        $this->assertStringContainsString('id="catalogue-refusalCodes"', $page);
        $this->assertStringContainsString('<code>/oauth/authorize</code>', $page);

        $start = strpos($page, 'id="operation-readSignInSecurity"');
        $this->assertNotFalse($start);
        $this->assertStringContainsString('<dd>Built in for own</dd>', substr($page, $start, (int) strpos($page, '</article>', $start) - $start), 'An operation built in alone prints whom it is built in for.');
    }

    public function test_the_page_is_counted_as_public_reading_and_refused_over_the_limit(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $values[RateLimitSettings::perSource(RateLimitClass::PublicReading)] = 2;
        $this->app->instance(SettingsReader::class, new StaticSettings($values));
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:'.implode(':', str_split(bin2hex(random_bytes(6)), 4)).'::1']);

        $this->get('/specification')->assertStatus(200);
        $this->get('/specification')->assertStatus(200);
        $refused = $this->get('/specification');

        $refused->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
    }
}
