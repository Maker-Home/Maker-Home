<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use Tests\Feature\Admin\AdminScreenTestCase;

/**
 * The words typed travel in a body (docs/design.md D212, SEC-18): the box's script asks for the results
 * page by POST, with the words in the body and the forgery secret beside them, so no address holds them;
 * the page answers the POST as it answers its address; a POST from another origin without the secret is
 * refused before the API is asked; and the page that draws the box carries the secret the script sends.
 */
final class LiveSearchTest extends AdminScreenTestCase
{
    /** The search's path at the API. */
    private const string GROUPS = '/api/v1/searchGroups';

    public function test_a_post_with_the_words_in_its_body_answers_the_results_page_for_them(): void
    {
        $this->signInHolding(['members.plan.view']);
        $this->api->answer('GET', self::GROUPS, 200, AdminSearchTest::found([AdminSearchTest::group('plans', [AdminSearchTest::line('plan', 'Sample plan')])]));

        $page = $this->post('/admin/search', ['search' => '  sample  ']);

        self::assertAdminPage($page);
        $page->assertSee('data-mh-search-results', false)->assertSee('Sample plan');
        $asked = $this->api->callsTo('GET', self::GROUPS);
        $this->assertCount(1, $asked);
        $this->assertSame('sample', $asked[0]['query']['search'] ?? null, 'The words of the body, trimmed, are the ones searched.');
    }

    public function test_a_post_reads_the_words_from_its_body_alone_and_never_from_its_address(): void
    {
        $this->signInHolding([]);

        $page = $this->post('/admin/search?search=fromTheAddress', []);

        self::assertAdminPage($page);
        $this->assertSame([], $this->api->callsTo('GET', self::GROUPS), 'A POST with no words in its body asks nothing.');
    }

    public function test_a_post_from_another_origin_without_the_secret_is_refused_before_the_api_is_asked(): void
    {
        // Laravel leaves the check out where the application's environment is testing; this test runs the
        // frontend's own check as a host runs it.
        $this->app['env'] = 'production';
        $this->assertFalse($this->app->runningUnitTests());
        $this->signInHolding([]);
        $this->get('/admin/search')->assertOk();
        $secret = $this->app->make('session.store')->token();
        $this->assertIsString($secret);
        $this->api->answer('GET', self::GROUPS, 200, AdminSearchTest::found([]));

        foreach (['cross-site', 'same-site', null] as $site) {
            $this->post('/admin/search', ['search' => 'anything'], $site === null ? [] : ['Sec-Fetch-Site' => $site])->assertStatus(419);
        }
        $this->assertSame([], $this->api->callsTo('GET', self::GROUPS), 'Refused before any call.');

        $this->post('/admin/search', ['search' => 'anything', '_token' => $secret], ['Sec-Fetch-Site' => 'same-site'])->assertOk();
        $this->assertCount(1, $this->api->callsTo('GET', self::GROUPS), 'The secret of the browser\'s session passes it.');
    }

    public function test_the_page_that_draws_the_box_carries_the_secret_the_script_sends(): void
    {
        $this->signInHolding([]);

        $page = $this->get('/admin/search');

        $page->assertSee('data-mh-search data-testid="searchBox"', false)->assertSee('name="_token"', false);
    }

    public function test_the_script_asks_by_post_with_the_words_in_the_body_and_keeps_an_address_for_the_page_alone(): void
    {
        $script = (string) file_get_contents(public_path('assets/search.js'));

        $parts = (string) file_get_contents(public_path('assets/parts.js'));

        $this->assertSame(0, preg_match_all('/\bfetch\(/', $script), 'The script asks public/assets/parts.js, which makes the call and reads the answer.');
        $this->assertStringContainsString("{ address: action.href, method: 'POST', body,", $script, 'It posts to the page\'s own address, the words in the body.');
        $this->assertStringContainsString("{ method: detail.method === 'POST' ? 'POST' : 'GET', body: detail.body,", $parts, 'The call is made as it is asked.');
        $this->assertStringContainsString("body.set('_token', secret.value);", $script, 'It sends the forgery secret beside them.');
        $this->assertStringContainsString('const body = new URLSearchParams({ search: words });', $script);
        $this->assertStringContainsString('window.history.replaceState(null, \'\', found.address);', $script, 'The results page alone takes an address for the words, once the person stops.');
    }
}
