<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\Lists\ListBar;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The Courses page's list bar (docs/design.md ADM-1, EVT-1), with the client faked: the search, Scheduled
 * and Needs a teacher from the start and Not meeting demand and Needs more instructors under Add filter,
 * with no Views, no Sort and no Export; the search and each filter sent to listCourses by its name from
 * the address; the two of demand kept only for a person shown them; and Apply redrawing the bar and the
 * results in place.
 */
final class CourseListBarTest extends AdminScreenTestCase
{
    /** The list's address. */
    private const string LIST = 'http://localhost/admin/courses';

    /** Who sees every field of the list. */
    private const array SEES_ALL = ['events.course.view', 'events.demand.view'];

    public function test_the_bar_offers_the_search_and_the_filters_with_no_views_sort_or_export_and_sends_nothing_unset(): void
    {
        $this->signInHolding(self::SEES_ALL);
        $this->api->answer('GET', '/api/v1/courses', 200, A::list([]));

        $html = (string) $this->get('/admin/courses')->assertOk()->getContent();

        $this->assertSame([[]], array_column($this->api->callsTo('GET', '/api/v1/courses'), 'query'));
        $form = self::between($html, '<form method="get" action="'.self::LIST.'"', '</form>');
        $this->assertStringContainsString('data-testid="listSearch"', $form);
        foreach (['scheduled' => 'Scheduled', 'needsTeacher' => 'Needs a teacher'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="mh-pill" >'.$label.'<#s', $form, $label.' is shown from the start.');
        }
        $this->assertLessThan(strpos($form, 'pill-needsTeacher'), strpos($form, 'pill-scheduled'));
        $more = self::between($form, 'data-testid="addFilter"', 'data-testid="apply"');
        $this->assertLessThan(strpos($more, 'more-needsMoreInstructors'), strpos($more, 'more-notMeetingDemand'));
        foreach (['data-testid="views"', 'data-testid="sort"', 'id="'.ListBar::EXPORT.'"', 'data-testid="clearAll"'] as $none) {
            $this->assertStringNotContainsString($none, $html);
        }
        $this->assertStringContainsString('data-testid="noCourses"', $html);
    }

    public function test_the_search_and_each_filter_are_sent_by_their_names_from_the_address(): void
    {
        $this->signInHolding(self::SEES_ALL);
        $this->api->answer('GET', '/api/v1/courses', 200, A::list([]));

        $html = (string) $this->get('/admin/courses?search=laser&scheduled=yes&needsTeacher=no&notMeetingDemand=yes&needsMoreInstructors=yes')->assertOk()->getContent();

        $this->assertSame(
            ['search' => 'laser', 'scheduled' => 'true', 'needsTeacher' => 'false', 'notMeetingDemand' => 'true', 'needsMoreInstructors' => 'true'],
            $this->api->callsTo('GET', '/api/v1/courses')[0]['query'],
        );
        $this->assertStringContainsString('>Needs more instructors: Yes', self::between($html, 'data-testid="pill-needsMoreInstructors"', '</details>'));
        $this->assertStringContainsString('data-testid="noCoursesMatch"', $html);
    }

    public function test_the_filters_of_demand_are_not_sent_for_a_person_not_shown_them(): void
    {
        $this->signInHolding(['events.course.view']);

        $this->get('/admin/courses?scheduled=yes&needsTeacher=yes&notMeetingDemand=yes')->assertRedirect(self::LIST.'?scheduled=yes');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/courses'), 'The address is mended before the list is read.');
    }

    public function test_apply_redraws_the_bar_and_the_results_in_place(): void
    {
        $this->signInHolding(self::SEES_ALL);
        $this->api->answer('GET', '/api/v1/courses', 200, A::list([], 'coursesNext'));

        $html = (string) $this->get('/admin/courses?scheduled=yes', InPlace::read(ListBar::TARGET))->assertOk()->getContent();

        $parts = InPlace::parts($html, ListBar::TARGET);
        $this->assertStringContainsString('>Scheduled: Yes', $parts[ListBar::PART]);
        $this->assertStringContainsString('data-testid="noCoursesMatch"', $parts[ListBar::RESULTS]);
        $this->assertStringContainsString('href="'.self::LIST.'?scheduled=yes&amp;cursor=coursesNext"', $parts[ListBar::RESULTS], 'The next page keeps the filters.');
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
