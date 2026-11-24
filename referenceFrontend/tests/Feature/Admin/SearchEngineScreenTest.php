<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\SearchEngine\ShowSearchEngine;
use App\Http\Middleware\AnswerModal;
use App\Support\Kit\NoPermission;
use Illuminate\Http\Client\Request as SentRequest;
use Tests\Support\InPlace;

/**
 * The search screen (docs/design.md ADM-13, R602) through the whole frontend, the API answering as the
 * contract describes readSearchState and startSearchRebuild: working, not working or not set up, a row
 * for each type with its records and what the copy holds, and a rebuild of one type or of all, offered
 * only to a person who may order one, sent in place and redrawing how search stands, with its refusal
 * beside the type's Rebuild.
 */
final class SearchEngineScreenTest extends SystemScreenTestCase
{
    public function test_a_working_engine_shows_each_type_with_its_records_and_what_the_copy_holds_and_offers_rebuilds(): void
    {
        $this->signInHolding(PermissionKey::SystemSearchStateView, PermissionKey::SystemSearchStateRebuild);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/searchState', 200, self::state(true, true, false, [['group' => 'people', 'records' => 1204, 'documents' => 1203], ['group' => 'clients', 'records' => 3, 'documents' => 3]]));

        $response = $this->get('/admin/searchEngine')->assertOk();

        $response->assertSee('Working. The search engine answers.')->assertDontSee('data-testid="rebuilding"', false);
        $response->assertSeeInOrder(['>Type</th>', '>Records</th>', '>In the search index</th>'], false);
        $response->assertSeeInOrder(['>People</td>', '>1,204</td>', '>1,203</td>', '>Apps</td>', '>3</td>'], false);
        $response->assertSee('data-testid="rebuildAll"', false)->assertSee('name="group" value="people"', false)->assertSee('name="group" value="clients"', false);
        $response->assertSee('Rebuild the search index of people?');
        self::assertNothingInline($response);
    }

    public function test_a_down_engine_says_not_working_and_not_known_while_a_run_is_at_work_it_says_so_and_rebuilds_are_drawn_disabled_without_the_permission(): void
    {
        $this->signInHolding(PermissionKey::SystemSearchStateView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/searchState', 200, self::state(true, false, true, [['group' => 'people', 'records' => 12, 'documents' => null]]));

        $response = $this->get('/admin/searchEngine')->assertOk();

        $response->assertSee('Not working. The search engine does not answer right now.')->assertSee('The search index is being brought up to date now.');
        $response->assertSeeInOrder(['>People</td>', '>12</td>', '>Not known</td>'], false);
        $response->assertDontSee(' id="rebuildAll"', false)->assertDontSee('name="group"', false);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="rebuildAll">Rebuild all/', (string) $response->getContent());
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="rebuild-people">Rebuild/', (string) $response->getContent());
    }

    public function test_the_page_drawn_with_the_view_permission_alone_leaves_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/searchEngine', [PermissionKey::SystemSearchStateView], function (): void {
            $this->organizationIn();
            $this->answer('GET', '/api/v1/searchState', 200, self::state(true, true, false, [['group' => 'people', 'records' => 12, 'documents' => 12]]));
        });
    }

    public function test_where_search_is_not_set_up_it_says_so_and_offers_no_rebuild(): void
    {
        $this->signInHolding(PermissionKey::SystemSearchStateView, PermissionKey::SystemSearchStateRebuild);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/searchState', 200, self::state(false, false, false, [['group' => 'people', 'records' => 4, 'documents' => null]]));

        $response = $this->get('/admin/searchEngine')->assertOk();

        $response->assertSee('Not set up. This server has no search engine set up, so nothing can be searched.');
        $response->assertDontSee('data-testid="rebuildAll"', false)->assertDontSee('name="group"', false);
    }

    public function test_a_rebuild_of_one_type_and_of_all_is_ordered_and_said(): void
    {
        $this->signInHolding(PermissionKey::SystemSearchStateView, PermissionKey::SystemSearchStateRebuild);
        $this->answer('POST', '/api/v1/searchState/rebuild', 202, ['group' => 'people', 'startedAt' => gmdate('Y-m-d\TH:i:s\Z')]);

        $this->post('/admin/searchEngine/rebuilds', ['group' => 'people'])->assertRedirect('http://localhost/admin/searchEngine');
        $this->assertSame('The search index of people is being rebuilt. It may take a few minutes.', session('admin.done'));
        $this->post('/admin/searchEngine/rebuilds')->assertRedirect('http://localhost/admin/searchEngine');
        $this->assertSame('The search index is being rebuilt. It may take a few minutes.', session('admin.done'));

        $this->assertSame([['group' => 'people'], []], array_map(static fn (SentRequest $request): array => self::bodyOf($request), $this->sent('POST', '/api/v1/searchState/rebuild')));
    }

    public function test_a_rebuild_the_api_refuses_is_shown_in_its_words_and_a_type_it_does_not_know_is_not_sent(): void
    {
        $this->signInHolding(PermissionKey::SystemSearchStateView, PermissionKey::SystemSearchStateRebuild);
        $this->refuse('POST', '/api/v1/searchState/rebuild', 409, 'searchRunInProgress', 'The search index is being brought up to date now. Try again when that is done.');

        $this->from('/admin/searchEngine')->post('/admin/searchEngine/rebuilds', ['group' => 'people'])->assertRedirect('http://localhost/admin/searchEngine');
        $this->assertSame('The search index is being brought up to date now. Try again when that is done.', session('admin.refusal')['message'] ?? null);
        $this->from('/admin/searchEngine')->post('/admin/searchEngine/rebuilds', ['group' => 'everything'])->assertRedirect('http://localhost/admin/searchEngine');

        $this->assertCount(1, $this->sent('POST', '/api/v1/searchState/rebuild'), 'A type it does not know rebuilds nothing.');
    }

    public function test_a_rebuild_in_place_redraws_how_search_stands_with_the_notice_and_a_refusal_beside_its_type(): void
    {
        $this->signInHolding(PermissionKey::SystemSearchStateView, PermissionKey::SystemSearchStateRebuild);
        $this->organizationIn();
        $this->answer('POST', '/api/v1/searchState/rebuild', 202, ['group' => 'people', 'startedAt' => gmdate('Y-m-d\TH:i:s\Z')]);
        $this->refuse('POST', '/api/v1/searchState/rebuild', 409, 'searchRunInProgress', 'The search index is being brought up to date now. Try again when that is done.');
        $groups = [['group' => 'people', 'records' => 12, 'documents' => 3], ['group' => 'clients', 'records' => 3, 'documents' => 3]];
        $this->answer('GET', '/api/v1/searchState', 200, self::state(true, true, true, $groups));
        $this->answer('GET', '/api/v1/searchState', 200, self::state(true, true, true, $groups));
        $page = 'http://localhost/admin/searchEngine';

        $this->call('POST', '/admin/searchEngine/rebuilds', ['group' => 'people'], [], [], InPlace::pressed(ShowSearchEngine::INDEX, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowSearchEngine::INDEX))->assertOk()->getContent();

        $this->assertStringContainsString('The search index is being brought up to date now.</p>', InPlace::part($html, ShowSearchEngine::INDEX));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The search index of people is being rebuilt. It may take a few minutes.</div>', $html);

        $this->call('POST', '/admin/searchEngine/rebuilds', ['group' => 'clients'], [], [], InPlace::pressed(ShowSearchEngine::INDEX, $page))->assertRedirect($page);
        $index = InPlace::part((string) $this->get($page)->assertOk()->getContent(), ShowSearchEngine::INDEX);

        $this->assertMatchesRegularExpression('#name="group" value="clients">.*?</tr>\s*<tr data-testid="rebuildRefused">.*?Try again when that is done\.#s', $index);
        $this->assertSame(1, substr_count($index, 'Try again when that is done.'), 'Said once, beside its control.');
    }

    public function test_a_person_the_api_refuses_sees_its_words_and_the_menu_offers_search_only_to_one_who_may_see_it(): void
    {
        $this->signInHolding(PermissionKey::SystemLogEntryView);
        $this->organizationIn();
        $this->refuse('GET', '/api/v1/searchState', 403, 'permissionMissing', 'You may not see how search stands.');

        $this->get('/admin/searchEngine')->assertForbidden()->assertSee('You may not see how search stands.')->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">Search</span>', false);
    }

    public function test_the_menu_offers_search_to_a_person_who_may_see_it(): void
    {
        $this->signInHolding(PermissionKey::SystemSearchStateView);
        $this->homeWithNoQueues();

        $this->get('/admin')->assertOk()->assertSee('<span class="nav-link-title">Search</span>', false);
    }

    /**
     * How search stands, as readSearchState answers it.
     *
     * @param  bool  $setUp  Whether it is set up.
     * @param  bool  $working  Whether the engine answers.
     * @param  bool  $rebuilding  Whether a run is at work.
     * @param  list<array<string, mixed>>  $groups  Each group's counts.
     * @return array<string, mixed>
     */
    private static function state(bool $setUp, bool $working, bool $rebuilding, array $groups): array
    {
        return ['etag' => '"r168110e8dfc71424a58f7690babf160a"', 'setUp' => $setUp, 'working' => $working, 'rebuilding' => $rebuilding, 'groups' => $groups];
    }
}
