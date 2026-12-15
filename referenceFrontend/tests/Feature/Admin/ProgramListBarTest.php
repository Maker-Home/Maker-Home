<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\Lists\ListBar;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The Programs page's list bar (docs/design.md ADM-1, EVT-1), with the client faked: the search, Scheduled
 * and Needs a teacher from the start and Unmet demand and Needs more instructors under Add filter,
 * and Sort with its four orders after Apply (its Views and Export are ListReportsOnScreensTest's); the
 * search, each filter and the order sent to listPrograms by its name from the address; the two of demand kept only for a person shown them; and Apply
 * redrawing the bar and the results in place.
 */
final class ProgramListBarTest extends AdminScreenTestCase
{
    /** The list's address. */
    private const string LIST = 'http://localhost/admin/programs';

    /** Who sees every field of the list. */
    private const array SEES_ALL = ['events.program.view', 'events.demand.view'];

    public function test_the_bar_offers_the_search_the_filters_and_the_sort_and_sends_nothing_unset(): void
    {
        $this->signInHolding(self::SEES_ALL);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([]));

        $html = (string) $this->get('/admin/programs')->assertOk()->getContent();

        $this->assertSame([['returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/programs'), 'query'));
        $form = self::between($html, '<form method="get" action="'.self::LIST.'"', '</form>');
        $this->assertStringContainsString('data-testid="listSearch"', $form);
        foreach (['scheduled' => 'Scheduled', 'needsTeacher' => 'Needs a teacher'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', $form, $label.' is shown from the start.');
        }
        $this->assertLessThan(strpos($form, 'pill-needsTeacher'), strpos($form, 'pill-scheduled'));
        $more = self::between($form, 'data-testid="addFilter"', 'data-testid="apply"');
        $this->assertLessThan(strpos($more, 'more-needsMoreInstructors'), strpos($more, 'more-unmetDemand'));
        $this->assertStringNotContainsString('data-testid="clearAll"', $html);
        $sort = self::between($html, 'data-testid="sort"', '</details>');
        $this->assertLessThan(strpos($html, 'data-testid="sort"'), strpos($html, 'data-testid="apply"'), 'Sort stands after Apply.');
        $this->assertMatchesRegularExpression('#value="name"\s*>\s*<span>Name, A to Z</span>.*value="-name"\s*>\s*<span>Name, Z to A</span>.*value="lastSession"\s*>\s*<span>Last offered, oldest first</span>.*value="-lastSession"\s*>\s*<span>Last offered, newest first</span>#s', $sort);
        $this->assertStringContainsString('data-testid="noPrograms"', $html);
    }

    public function test_the_search_each_filter_and_the_order_are_sent_by_their_names_from_the_address(): void
    {
        $this->signInHolding(self::SEES_ALL);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([]));

        $html = (string) $this->get('/admin/programs?search=laser&scheduled=yes&needsTeacher=no&unmetDemand=yes&needsMoreInstructors=yes&sort=-lastSession')->assertOk()->getContent();

        $this->assertSame(
            ['search' => 'laser', 'scheduled' => 'true', 'needsTeacher' => 'false', 'unmetDemand' => 'true', 'needsMoreInstructors' => 'true', 'sort' => '-lastSession', 'returnTotalSize' => 'true'],
            $this->api->callsTo('GET', '/api/v1/programs')[0]['query'],
        );
        $this->assertStringContainsString('>Needs more instructors: Yes', self::between($html, 'data-testid="pill-needsMoreInstructors"', '</details>'));
        $this->assertStringContainsString('data-testid="noProgramsMatch"', $html);
    }

    public function test_the_filters_of_demand_are_not_sent_for_a_person_not_shown_them(): void
    {
        $this->signInHolding(['events.program.view']);

        $this->get('/admin/programs?scheduled=yes&needsTeacher=yes&unmetDemand=yes')->assertRedirect(self::LIST.'?scheduled=yes');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/programs'), 'The address is mended before the list is read.');
    }

    public function test_apply_redraws_the_bar_and_the_results_in_place(): void
    {
        $this->signInHolding(self::SEES_ALL);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([], 'programsNext'));

        $html = (string) $this->get('/admin/programs?scheduled=yes', InPlace::read(ListBar::TARGET))->assertOk()->getContent();

        $parts = InPlace::parts($html, ListBar::TARGET);
        $this->assertStringContainsString('>Scheduled: Yes', $parts[ListBar::PART]);
        $this->assertStringContainsString('data-testid="noProgramsMatch"', $parts[ListBar::RESULTS]);
        $this->assertStringContainsString('href="'.self::LIST.'?scheduled=yes&amp;cursor=programsNext"', $parts[ListBar::RESULTS], 'The next page keeps the filters.');
    }

    /**
     * The part of a page from one string to the next after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part starts.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page draws '.$from.'.');
        $end = strpos($html, $to, $start + strlen($from));
        self::assertNotFalse($end, 'The page draws '.$to.' after '.$from.'.');

        return substr($html, $start, $end - $start);
    }
}
