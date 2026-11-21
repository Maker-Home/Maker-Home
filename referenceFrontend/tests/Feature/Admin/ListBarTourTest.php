<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Admin\Lists\ListBarTour;
use App\Support\Tours\TourStep;

/**
 * The guided tour of the bar over an admin list (docs/design.md POR-21, ADM-1), on the list of people:
 * one tour declared for the bar, drawn by <x-list-bar> under its row and marked to start by itself, with
 * the "?" button, named Take the tour, last in the row, and each control it lights naming itself as the step's target.
 */
final class ListBarTourTest extends AdminTestCase
{
    private const string PEOPLE = '/api/v1/people';

    /** Every permission that shows a field of the list. */
    private const array SEES_ALL = [
        PermissionKey::MembersPersonList, PermissionKey::MembersPersonView, PermissionKey::MembersMembershipView,
        PermissionKey::MembersPlanView, PermissionKey::MoneyPaymentMethodView,
    ];

    public function test_the_tour_is_declared_with_its_name_its_version_and_nine_steps_in_order(): void
    {
        $tour = ListBarTour::tour();

        $this->assertSame(['listBar', 1], [$tour->name, $tour->version]);
        $this->assertSame([
            ['barViews', 'Views', 'A view is a set of filters and an order. The built-in views come first, then yours and the ones others share.'],
            ['barSearch', 'Search', 'Type what to find. Enter is the same as Apply.'],
            ['barFilters', 'Filters', 'On a phone the filters are under Filters.'],
            ['barFilter', 'A filter', 'Each filter is a menu. Pick a choice, or Any for no filter.'],
            ['barAddFilter', 'Add filter', 'The filters not on the bar are here. Pick one to add it.'],
            ['barApply', 'Apply', 'Nothing changes until you press Apply. It sends the search, the filters and the order together.'],
            ['barSort', 'Sort', 'Choose the order of the list, then press Apply.'],
            ['barClearAll', 'Clear all', 'Removes every filter and the search. The order stays.'],
            ['barViews', 'Save view', 'To keep these filters and this order, open Views and press Save as new view. Save view updates the view that is open.'],
        ], array_map(static fn (TourStep $step): array => [$step->target, $step->title, $step->text], $tour->steps));
    }

    public function test_the_list_of_people_draws_the_tour_to_start_by_itself_and_the_question_mark_last_in_the_bars_row(): void
    {
        $page = $this->people('/admin/people?standing=lapsed');

        $this->assertStringContainsString('<ol class="mh-tour" hidden data-mh-tour="listBar" data-mh-tour-version="1" data-mh-tour-auto data-mh-tour-taken="unknown" data-testid="tour">', $page);
        $this->assertSame(9, substr_count($page, '<li data-mh-tour-step data-mh-tour-for="bar'));
        $this->assertMatchesRegularExpression('#data-testid="clearAll" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults listExport">Clear all</a>\s*<button type="button" class="btn btn-icon mh-btn--soft mh-tour-help" data-mh-tour-start hidden aria-label="Take the tour" title="Take the tour" data-testid="tourStart">\?</button>\s*</div>\s*<ol class="mh-tour"#', $page, 'The "?" button, named Take the tour, is the last control of the row, and the tour stands under it.');
        $this->assertSame(1, substr_count($page, 'src="/assets/tour.js?v='));
        $this->assertSame(1, substr_count($page, 'src="/assets/vendor/driver.js/driver.js.iife.js?v='));
    }

    public function test_each_target_is_on_the_control_it_names_and_clear_all_only_while_something_is_set(): void
    {
        $set = $this->people('/admin/people?search=ada&standing=lapsed');
        $plain = $this->people('/admin/people');

        foreach ([
            'barViews' => '<details class="mh-bar__menu" data-testid="views" data-mh-tour-target="barViews">',
            'barSearch' => '<div class="mh-bar__search" data-testid="listSearch" data-mh-tour-target="barSearch">',
            'barFilters' => 'data-testid="filtersOpen" data-mh-tour-target="barFilters">',
            'barFilter' => '<details class="mh-bar__menu" data-testid="pill-standing" data-mh-tour-target="barFilter" data-mh-pill',
            'barAddFilter' => '<details class="mh-bar__menu" data-testid="addFilter" data-mh-tour-target="barAddFilter" data-mh-add-menu>',
            'barSort' => '<details class="mh-bar__menu" data-testid="sort" data-mh-tour-target="barSort" data-mh-pill',
            'barApply' => '<button type="submit" class="btn btn-primary" data-testid="apply" data-mh-tour-target="barApply">Apply</button>',
            'barClearAll' => 'data-testid="clearAll" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults listExport">Clear all</a>',
        ] as $target => $control) {
            $this->assertStringContainsString($control, $set, $target);
            $this->assertSame(1, substr_count($set, 'data-mh-tour-target="'.$target.'"'), $target.' is on one control.');
        }
        $this->assertStringNotContainsString('data-mh-tour-target="barClearAll"', $plain, 'Clear all is drawn only while a filter, the search or a view is set.');
        $this->assertStringContainsString('data-mh-tour-for="barClearAll"', $plain, 'Its step is declared still, and left out where the tour runs.');
    }

    /**
     * The list of people at that address, for a caller shown every field, as drawn.
     *
     * @param  string  $address  The list's address.
     */
    private function people(string $address): string
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan('PlanPlanPlanPlanPlan01')]));

        return (string) $this->get($address)->assertOk()->getContent();
    }
}
