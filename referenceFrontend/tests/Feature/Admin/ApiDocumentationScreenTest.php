<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Support\Admin\ApiDocumentationPage;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The admin's API documentation page (docs/design.md API-9, SEC-18, SEC-19): the committed viewer, its
 * reporting turned off, drawing the contract it reads from the frontend's own address, under a policy
 * that differs from every other page's by the inline styles alone; the contract passed on as the
 * server answers it; the entry offered to everyone signed in; and both addresses closed to a browser
 * nobody is signed in through.
 */
final class ApiDocumentationScreenTest extends AdminScreenTestCase
{
    /** The viewer's committed file. */
    private const string VIEWER = 'assets/vendor/redoc/redoc.standalone.js';

    public function test_the_page_draws_the_viewer_from_the_frontend_with_its_reporting_off_and_calls_no_operation(): void
    {
        $this->signInHolding([]);

        $page = $this->get('/admin/apiDocumentation');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'API documentation');
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/vendor/redoc/redoc\.standalone\.js\?v=\d+"></script>#', $html);
        $this->assertSame(1, preg_match_all('/<redoc\b[^>]*>/', $html, $elements));
        $this->assertSame('<redoc spec-url="/admin/apiDocumentation/openapi.json" disable-telemetry="true" sanitize="true" data-testid="apiDocumentation">', $elements[0][0]);
        $this->assertDoesNotMatchRegularExpression('/(src|href)="(https?:)?\/\/(?!source\.mh\.test\/|localhost[\/"])/i', $html, 'Nothing from another host.');
        preg_match_all('/<(?:script|link)\b[^>]*\b(?:src|href)="([^"]*)"/i', $html, $loaded);
        foreach ($loaded[1] as $address) {
            $this->assertMatchesRegularExpression('#^/(assets|feedbackWidget)/#', $address, 'Every script and stylesheet is the frontend\'s own.');
        }
        $page->assertSeeInOrder(['<noscript>', 'This page needs JavaScript.', 'href="/admin/apiDocumentation/openapi.json"', 'Download the OpenAPI file', '</noscript>'], false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/specification'), 'The viewer reads the contract in the browser, not as the page opens.');
    }

    public function test_the_entry_stands_in_connections_after_the_api_keys(): void
    {
        $this->signInHolding(array_map(static fn (PermissionKey $key): string => $key->value, PermissionKey::cases()));

        $page = $this->get('/admin/apiDocumentation');

        self::assertMenuEntryIn($page, 'API documentation', 'Sys Settings');
        $page->assertSeeInOrder(['<span class="nav-link-title">API keys</span>', '<span class="nav-link-title">API documentation</span>'], false);
    }

    public function test_the_page_alone_allows_inline_styles_and_nothing_else_beyond_the_strict_policy(): void
    {
        $this->signInHolding([]);

        $page = $this->get('/admin/apiDocumentation');

        $page->assertHeader(ContentSecurityHeaders::HEADER, ApiDocumentationPage::POLICY);
        $this->assertSame(str_replace("style-src 'self';", "style-src 'self' 'unsafe-inline';", ContentSecurityHeaders::POLICY), ApiDocumentationPage::POLICY);
        $this->assertStringNotContainsString('unsafe-eval', ApiDocumentationPage::POLICY);
        $this->assertStringNotContainsString('http', ApiDocumentationPage::POLICY, 'No other host.');
    }

    public function test_every_other_page_keeps_the_strict_policy_the_contracts_address_included(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/specification', 200, self::contract());
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([]));

        foreach (['/admin/apiDocumentation/openapi.json', '/admin/keys', '/admin', '/admin/apiDocumentation/other', '/admin/apiDocumentationMore'] as $path) {
            $this->assertSame(ContentSecurityHeaders::POLICY, $this->get($path)->headers->get(ContentSecurityHeaders::HEADER), $path);
        }
    }

    public function test_the_contract_is_what_the_server_answered_through_the_frontends_own_address(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', '/api/v1/specification', 200, self::contract());

        $answer = $this->get('/admin/apiDocumentation/openapi.json');

        $answer->assertOk();
        $this->assertStringStartsWith('application/json', (string) $answer->headers->get('Content-Type'));
        $this->assertEquals(json_decode((string) json_encode(self::contract()), false), json_decode((string) $answer->getContent(), false));
        $this->assertStringContainsString('"schemas":{"Nothing":{}}', (string) $answer->getContent(), 'An empty object inside stays an object.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/specification'));
    }

    public function test_an_empty_contract_is_still_an_object(): void
    {
        $this->signInHolding([]);
        // The fake writes an empty array as `[]`, which the contract's object does not match; the client
        // takes it as it takes `{}`, an object with no fields.
        $this->api->answerOutsideTheContract('GET', '/api/v1/specification', 200, []);

        $this->assertSame('{}', $this->get('/admin/apiDocumentation/openapi.json')->assertOk()->getContent());
    }

    public function test_a_refused_read_of_the_contract_is_the_admins_refused_page(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', '/api/v1/specification', 429, A::refusal('overLimit', 'Too many requests. Try again in a minute.'));

        $answer = $this->get('/admin/apiDocumentation/openapi.json');

        self::assertAdminPage($answer, 429);
        $answer->assertSee('Too many requests. Try again in a minute.');
    }

    public function test_a_browser_nobody_is_signed_in_through_is_sent_to_sign_in_from_both_addresses(): void
    {
        foreach (['/admin/apiDocumentation', '/admin/apiDocumentation/openapi.json'] as $path) {
            $this->get($path)->assertRedirectContains('/signIn?returnTo=');
        }
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/specification'));
    }

    public function test_the_committed_viewer_is_the_file_its_readme_names(): void
    {
        $readme = (string) file_get_contents(public_path('assets/vendor/redoc/README.md'));

        $stated = preg_match('/SHA-256 of the file \| `([0-9a-f]{64})`/', $readme, $found) === 1 ? $found[1] : null;
        $this->assertNotNull($stated, 'The README states the file\'s SHA-256.');
        $this->assertSame($stated, hash_file('sha256', public_path(self::VIEWER)));
        $this->assertFileExists(public_path('assets/vendor/redoc/LICENSE'));
    }

    /**
     * A small contract as readSpecification answers it, with an empty object inside.
     *
     * @return array<string, mixed>
     */
    private static function contract(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Sample API', 'version' => '1.0.0'],
            'paths' => ['/samples' => ['get' => ['operationId' => 'listSamples', 'responses' => ['200' => ['description' => 'The samples.']]]]],
            'components' => ['schemas' => ['Nothing' => new \stdClass]],
        ];
    }
}
