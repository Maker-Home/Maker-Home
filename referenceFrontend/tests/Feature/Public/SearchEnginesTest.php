<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use App\Http\Controllers\Public\SearchEngines\ShowSitemap;
use Illuminate\Contracts\Cache\Factory;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\ProgramAnswers;

/**
 * The robots file and the sitemap (docs/design.md POR-24), with the client faked: the robots file allows the
 * public pages, disallows the prefixes of the private ones and names the sitemap; the sitemap lists the home,
 * Classes, each class listed and each coming session by its canonical address, read once an hour.
 */
final class SearchEnginesTest extends PortalTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(Factory::class)->store(ShowSitemap::STORE)->forget(ShowSitemap::KEY);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->app->make(Factory::class)->store(ShowSitemap::STORE)->forget(ShowSitemap::KEY);
        parent::tearDown();
    }

    public function test_the_robots_file_allows_the_public_pages_keeps_crawlers_from_the_others_and_names_the_sitemap(): void
    {
        $robots = $this->get('/robots.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');

        $text = (string) $robots->getContent();
        $this->assertStringStartsWith("User-agent: *\nAllow: /\nAllow: /lists/join\n", $text);
        foreach (['/sign-in', '/portal', '/admin', '/hardware', '/checkout', '/walk-in'] as $prefix) {
            $this->assertStringContainsString("\nDisallow: {$prefix}\n", $text);
        }
        $this->assertStringNotContainsString('Disallow: /programs', $text);
        $this->assertStringNotContainsString('Disallow: /sessions', $text);
        $this->assertStringEndsWith("\nSitemap: http://localhost/sitemap.xml\n", $text);
    }

    public function test_the_sitemap_lists_the_home_classes_each_class_and_each_coming_session_and_is_read_once_an_hour(): void
    {
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([ProgramAnswers::program('lathe', ['name' => 'Wood lathe'])]));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([C::session('event', 'Sample class', new \DateTimeImmutable('2030-01-15T18:00:00Z'))]));

        $first = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $second = $this->get('/sitemap.xml')->assertOk();

        $xml = simplexml_load_string((string) $first->getContent());
        $this->assertNotFalse($xml);
        $this->assertSame([
            'http://localhost',
            'http://localhost/classes',
            'http://localhost/programs/'.A::id('lathe').'/wood-lathe',
            'http://localhost/sessions/'.A::id('event').'/sample-program-2030-01-15',
        ], array_map(static fn (\SimpleXMLElement $url): string => (string) $url->loc, iterator_to_array($xml->url, false)));
        $this->assertSame((string) $first->getContent(), (string) $second->getContent());
        $this->assertSame([['type' => 'class', 'limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/programs'), 'query'), 'The second is read from the cache.');
        $this->assertSame([['state' => 'published', 'audience' => 'everyone', 'coming' => 'true', 'limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/sessions'), 'query'));
    }

    public function test_the_sitemap_is_unavailable_and_kept_by_nobody_while_a_list_cannot_be_read(): void
    {
        $this->api->respond('GET', '/api/v1/programs', 503, A::refusal('unavailable', 'Later.'));
        $this->api->respond('GET', '/api/v1/sessions', 200, A::list([]));

        $this->get('/sitemap.xml')->assertStatus(503)->assertHeader('Cache-Control', 'no-store, private');
    }
}
