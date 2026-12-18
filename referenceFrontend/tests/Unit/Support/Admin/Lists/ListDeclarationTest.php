<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Lists;

use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListReader;
use PHPUnit\Framework\TestCase;

/**
 * What a list's declaration gives its report and takes back from a saved view (docs/design.md ADM-1,
 * REP-3): a range of days the operation takes as moments goes to the operation and to the report as the
 * moment each day begins in the organization's time zone, and a saved view's moment comes back as the
 * day it falls on there; a range kept as days stays days; and a filter another page sets is given to the
 * report and kept from a view like any other.
 */
final class ListDeclarationTest extends TestCase
{
    /** A time zone where a day and the moment it begins differ. */
    private const string ZONE = 'America/New_York';

    public function test_a_day_of_a_range_taken_as_moments_is_the_moment_it_begins_in_the_zone(): void
    {
        $query = ListReader::read(self::list(), ['raisedFrom' => '2030-01-01', 'raisedBefore' => '2030-07-01']);
        $zone = new \DateTimeZone(self::ZONE);

        $this->assertSame('2030-01-01T00:00:00-05:00', $query->moment('raisedFrom', $zone)?->format(\DateTimeInterface::ATOM));
        $this->assertSame('2030-07-01T00:00:00-04:00', $query->moment('raisedBefore', $zone)?->format(\DateTimeInterface::ATOM), 'The day\'s start in the zone as it stands that day.');
        $this->assertNull($query->moment('dueFrom', $zone), 'A day not set is no moment.');
    }

    public function test_the_report_is_given_each_day_taken_as_moments_as_its_moment_and_the_rest_as_the_address_holds_them(): void
    {
        $list = self::list();
        $query = ListReader::read($list, ['raisedFrom' => '2030-01-01', 'raisedBefore' => '2030-02-01', 'dueFrom' => '2030-03-01', 'overdue' => 'yes', 'personId' => 'PayerPay']);

        $this->assertSame([
            'raisedFrom' => '2030-01-01T05:00:00Z', 'raisedBefore' => '2030-02-01T05:00:00Z', 'dueFrom' => '2030-03-01',
            'overdue' => 'true', 'personId' => 'PayerPay',
        ], $list->reportParameters($query, new \DateTimeZone(self::ZONE)));
    }

    public function test_a_saved_views_moment_comes_back_as_its_day_in_the_zone(): void
    {
        $list = self::list();

        $query = $list->viewQuery(['raisedFrom' => '2030-01-01T05:00:00Z', 'raisedBefore' => '2030-01-01T04:59:59Z', 'dueFrom' => '2030-03-01', 'overdue' => 'false', 'personId' => 'PayerPay'], null, new \DateTimeZone(self::ZONE));

        $this->assertSame(['raisedFrom' => '2030-01-01', 'raisedBefore' => '2029-12-31', 'dueFrom' => '2030-03-01', 'overdue' => 'no', 'personId' => 'PayerPay'], $query);
        $this->assertSame([], ListReader::read($list, $list->viewQuery(['raisedFrom' => 'soon'], null, new \DateTimeZone(self::ZONE)))->values, 'A moment that cannot be read is dropped by the reader.');
    }

    public function test_a_range_through_its_last_day_and_a_filter_set_elsewhere_say_so(): void
    {
        $through = ListFilter::days('from', 'until', 'Meets')->throughLastDay();
        $elsewhere = ListFilter::record('personId', 'Payer', null)->setElsewhere();

        $this->assertTrue($through->lastDayIncluded);
        $this->assertFalse($through->moments);
        $this->assertFalse(ListFilter::days('from', 'until', 'Meets')->lastDayIncluded);
        $this->assertTrue($elsewhere->elsewhere);
        $this->assertNull($elsewhere->records);
        $this->assertFalse($elsewhere->shown);
    }

    public function test_a_choice_of_the_addresss_own_with_a_default_goes_to_the_report_as_what_it_sends_and_comes_back_from_a_view(): void
    {
        $list = new ListDeclaration('admin.things.index', 'listThings', report: 'thingList', filters: [
            ListFilter::choice('doneBy', 'Done by', ['people' => 'People', 'system' => 'The system', 'everything' => 'Everything'])
                ->sentAs('origin', ['people' => 'request', 'system' => 'job', 'everything' => null])->byDefault('people'),
        ]);
        $zone = new \DateTimeZone(self::ZONE);
        $parameters = static fn (array $address): array => $list->reportParameters(ListReader::read($list, $address), $zone);
        $back = static fn (array $view): array => ListReader::read($list, $list->viewQuery($view, null, $zone))->values;

        $this->assertSame([], ListReader::read($list, ['doneBy' => 'people'])->values, 'The address never holds the default.');
        $this->assertSame(['origin' => 'request'], $parameters([]), 'The report, which has no default, is given what the default sends.');
        $this->assertSame(['origin' => 'job'], $parameters(['doneBy' => 'system']));
        $this->assertSame([], $parameters(['doneBy' => 'everything']));
        $this->assertSame([], $back(['origin' => 'request']));
        $this->assertSame(['doneBy' => 'system'], $back(['origin' => 'job']));
        $this->assertSame(['doneBy' => 'everything'], $back([]), 'A view that holds no origin is everything.');
    }

    /**
     * A list with a range of days taken as moments, one kept as days, a yes or no and a payer set elsewhere.
     */
    private static function list(): ListDeclaration
    {
        return new ListDeclaration('admin.things.index', 'listThings', report: 'thingList', filters: [
            ListFilter::days('raisedFrom', 'raisedBefore', 'Created')->asMoments(),
            ListFilter::days('dueFrom', 'dueBefore', 'Due'),
            ListFilter::yesOrNo('overdue', 'Overdue'),
            ListFilter::record('personId', 'Payer', null)->setElsewhere(),
        ]);
    }
}
