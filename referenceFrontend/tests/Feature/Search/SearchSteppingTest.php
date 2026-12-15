<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\ApiClient\PermissionKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * Stepping through a search's results from a record's page (docs/design.md ADM-1, D212, readSearchNeighbors),
 * with the client faked: a line of the people and of the sessions carries the address of its group's page
 * of lines and its place among them, on the page of every group's first lines and on a group's page, where
 * the place counts the pages before; a line of another group carries neither. A person's page opened from
 * a search draws Back to the search's page and Previous and Next to the neighbors the server answers, with
 * no place, and draws Back alone, calling nothing, for an address or a place it cannot check, and where
 * the read fails: to the page the address names where it is a page of the admin screens, and to the list
 * of people otherwise.
 */
final class SearchSteppingTest extends AdminTestCase
{
    /** The address of the group's page of people found for "ada", as a line carries it. */
    private const string FROM = '/admin/search/people?search=ada';

    /** The path of the read of the person's neighbors in the search. */
    private const string NEIGHBORS = '/api/v1/searchGroups/people/results/'.self::OTHER.'/neighbors';

    public function test_a_line_of_the_people_and_of_the_events_carries_its_groups_page_and_its_place_and_a_program_neither(): void
    {
        $this->holding();
        $this->api->respond('GET', '/api/v1/searchGroups', 200, AdminSearchTest::found([
            AdminSearchTest::group('people', [AdminSearchTest::line('ada', 'Ada Sample'), AdminSearchTest::line('adam', 'Adam Sample')]),
            AdminSearchTest::group('sessions', [AdminSearchTest::line('open', 'Ada night')]),
            AdminSearchTest::group('programs', [AdminSearchTest::line('wood', 'Ada basics')]),
        ]));

        $html = (string) $this->get('/admin/search?search=ada')->assertOk()->getContent();

        $this->assertStringContainsString('href="http://localhost/admin/people/'.A::id('adam').'?from='.rawurlencode(self::FROM).'&amp;at=2"', $html, 'The second line under its heading is at 2.');
        $this->assertStringContainsString('href="http://localhost/admin/sessions/'.A::id('open').'?from='.rawurlencode('/admin/search/sessions?search=ada').'&amp;at=1"', $html);
        $this->assertStringContainsString('href="http://localhost/admin/programs/'.A::id('wood').'"', $html, 'A program\'s page does not step, so its line carries nothing.');
    }

    public function test_a_line_on_a_groups_second_page_carries_that_page_and_counts_the_page_before(): void
    {
        $this->holding();
        $this->api->respond('GET', '/api/v1/searchGroups/people/results', 200, A::list([AdminSearchTest::line('ada', 'Ada Sample'), AdminSearchTest::line('adam', 'Adam Sample')]));
        $from = '/admin/search/people?search=ada&cursor=pageTwo&before%5B0%5D=';

        $html = (string) $this->get($from)->assertOk()->getContent();

        $this->assertSame(['search' => 'ada', 'cursor' => 'pageTwo', 'limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/searchGroups/people/results')[0]['query'], 'The page asks for its fifty lines by name.');
        $this->assertStringContainsString('href="http://localhost/admin/people/'.A::id('ada').'?from='.rawurlencode($from).'&amp;at=51"', $html);
        $this->assertStringContainsString('href="http://localhost/admin/people/'.A::id('adam').'?from='.rawurlencode($from).'&amp;at=52"', $html);
    }

    public function test_a_persons_page_opened_from_a_search_steps_to_the_neighbors_the_server_answers_and_draws_no_place(): void
    {
        $this->openablePerson();
        $this->api->respond('GET', self::NEIGHBORS, 200, self::neighbors(['id' => self::THIRD, 'etag' => '"rc62850491e201d1bae5fc8980c18eebf"', 'name' => 'Before Sample'], ['id' => self::ME, 'etag' => '"r0567f60752e525b4d654564251238925"', 'name' => 'After Sample']));

        $html = (string) $this->get('/admin/people/'.self::OTHER.'?from='.rawurlencode(self::FROM).'&at=3')->assertOk()->getContent();

        $this->assertSame(['search' => 'ada', 'at' => '3'], $this->api->callsTo('GET', self::NEIGHBORS)[0]['query']);
        $steps = self::stepping($html);
        $this->assertStringContainsString('aria-label="Step through the list"', $steps);
        $this->assertStringContainsString('href="'.e(self::FROM).'" title="Back to the list" data-testid="back"', $steps, 'Back to the search\'s page as it stands.');
        $this->assertStringContainsString('href="http://localhost/admin/people/'.self::THIRD.'?from='.rawurlencode(self::FROM).'&amp;at=2" rel="prev"', $steps);
        $this->assertStringContainsString('Previous result: Before Sample', $steps);
        $this->assertStringContainsString('href="http://localhost/admin/people/'.self::ME.'?from='.rawurlencode(self::FROM).'&amp;at=4" rel="next"', $steps);
        $this->assertStringContainsString('Next result: After Sample', $steps);
        $this->assertStringNotContainsString('data-testid="place"', $steps, 'A search answers no place.');
    }

    public function test_at_either_end_the_missing_step_is_drawn_disabled(): void
    {
        $this->openablePerson();
        $this->api->respond('GET', self::NEIGHBORS, 200, self::neighbors(null, null));

        $steps = self::stepping((string) $this->get('/admin/people/'.self::OTHER.'?from='.rawurlencode(self::FROM).'&at=1')->assertOk()->getContent());

        $this->assertStringContainsString('<span class="btn btn-outline-secondary disabled" aria-disabled="true" title="Previous result" data-testid="previous">', $steps);
        $this->assertStringContainsString('<span class="btn btn-outline-secondary disabled" aria-disabled="true" title="Next result" data-testid="next">', $steps);
    }

    public function test_a_result_no_longer_among_the_lines_says_so_and_next_keeps_its_place(): void
    {
        $this->openablePerson();
        $this->api->respond('GET', self::NEIGHBORS, 200, self::neighbors(['id' => self::THIRD, 'etag' => '"rc62850491e201d1bae5fc8980c18eebf"', 'name' => 'Before Sample'], ['id' => self::ME, 'etag' => '"r0567f60752e525b4d654564251238925"', 'name' => 'After Sample'], false));

        $steps = self::stepping((string) $this->get('/admin/people/'.self::OTHER.'?from='.rawurlencode(self::FROM).'&at=3')->assertOk()->getContent());

        $this->assertStringContainsString('<span class="mh-steps__place" data-testid="place">No longer in this list.</span>', $steps);
        $this->assertStringContainsString('href="http://localhost/admin/people/'.self::ME.'?from='.rawurlencode(self::FROM).'&amp;at=3" rel="next"', $steps, 'The line now at its place is the one after it.');
    }

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function queriesNotChecked(): array
    {
        return [
            'a search of another site' => ['?from='.rawurlencode('https://elsewhere.example'.self::FROM).'&at=2', null],
            'another group\'s page' => ['?from='.rawurlencode('/admin/search/sessions?search=ada').'&at=2', '/admin/search/sessions?search=ada'],
            'the member\'s page of the group' => ['?from='.rawurlencode('/portal/search/people?search=ada').'&at=2', null],
            'a place of 0' => ['?from='.rawurlencode(self::FROM).'&at=0', self::FROM],
            'a place of 251' => ['?from='.rawurlencode(self::FROM).'&at=251', self::FROM],
            'no place' => ['?from='.rawurlencode(self::FROM), self::FROM],
        ];
    }

    #[DataProvider('queriesNotChecked')]
    public function test_an_address_or_a_place_that_fails_a_check_draws_back_alone_and_calls_nothing(string $query, ?string $back): void
    {
        $this->openablePerson();

        self::assertBackAlone((string) $this->get('/admin/people/'.self::OTHER.$query)->assertOk()->getContent(), $back);
        $this->assertSame([], $this->api->callsTo('GET', self::NEIGHBORS));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/searchGroups/sessions/results/'.self::OTHER.'/neighbors'));
    }

    public function test_a_read_that_fails_draws_back_alone(): void
    {
        $this->openablePerson();
        $this->api->respond('GET', self::NEIGHBORS, 503, self::refusal('unavailable', 'Search is not working right now. Every list still has its own filter.'));

        self::assertBackAlone((string) $this->get('/admin/people/'.self::OTHER.'?from='.rawurlencode(self::FROM).'&at=2')->assertOk()->getContent(), self::FROM);
        $this->assertCount(1, $this->api->callsTo('GET', self::NEIGHBORS));
    }

    /**
     * The stepping part draws Back alone: to the page of the admin screens given, or else to the list of
     * people with nothing set.
     *
     * @param  string  $html  The page.
     * @param  ?string  $back  The page of the admin screens it leads to; null for the list of people.
     */
    private static function assertBackAlone(string $html, ?string $back = null): void
    {
        $steps = self::stepping($html);
        $words = $back === null ? 'Back to the list' : 'Back to the page you came from';
        self::assertStringContainsString('aria-label="'.$words.'"', $steps);
        self::assertStringContainsString('<a class="btn btn-outline-primary" href="'.e($back ?? 'http://localhost/admin/people').'" title="'.$words.'" data-testid="back">', $steps);
        self::assertStringNotContainsString('data-testid="previous"', $steps);
        self::assertStringNotContainsString('data-testid="next"', $steps);
    }

    /**
     * Sign in a person who may list and read people, and script the person's page's reads.
     */
    private function openablePerson(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER, ['roles' => [], 'memberships' => []]));
    }

    /**
     * The answer of readSearchNeighbors, which answers no place and no total.
     *
     * @param  ?array{id: string, name: string}  $previous  The result before.
     * @param  ?array{id: string, name: string}  $next  The result after.
     * @param  bool  $inList  Whether the result is among the lines.
     * @return array<string, mixed>
     */
    private static function neighbors(?array $previous, ?array $next, bool $inList = true): array
    {
        return ['etag' => '"r1c14bd9724288648b5d8c1ff5cc0cd45"', 'previous' => $previous, 'next' => $next, 'place' => null, 'totalSize' => null, 'totalSizeIsMore' => false, 'inList' => $inList];
    }

    /**
     * The stepping part of a page.
     *
     * @param  string  $html  The page.
     */
    private static function stepping(string $html): string
    {
        self::assertSame(1, preg_match('#<nav class="mh-steps[^"]*"[^>]*data-testid="stepping">.*?</nav>#s', $html, $found), 'The page draws its stepping.');

        return $found[0] ?? '';
    }
}
