<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Lists;

use App\Http\Controllers\Admin\People\PeopleList;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListReader;
use PHPUnit\Framework\TestCase;

/**
 * The one reader of a list's address (docs/design.md ADM-1): it keeps each field the list declares whose
 * value the operation allows, in the order the list's address writes them, and drops everything else,
 * a filter offered only beside another among it where that other is not kept.
 */
final class ListReaderTest extends TestCase
{
    public function test_it_keeps_what_the_operation_allows_in_the_lists_order(): void
    {
        $query = ListReader::read(PeopleList::declaration(), [
            'cursor' => 'pageTwo', 'sort' => '-displayName', 'hasSignIn' => 'no', 'planId' => 'PlanPlanPlanPlanPlan01',
            'standing' => 'lapsed', 'search' => 'ada', 'savedMethod' => 'chargeable',
        ]);

        $this->assertSame(['search' => 'ada', 'standing' => 'lapsed', 'planId' => 'PlanPlanPlanPlanPlan01', 'hasSignIn' => 'no', 'savedMethod' => 'chargeable', 'sort' => '-displayName', 'cursor' => 'pageTwo'], $query->values);
        $this->assertFalse($query->bool('hasSignIn'));
        $this->assertSame(['search' => 'ada', 'standing' => 'lapsed', 'planId' => 'PlanPlanPlanPlanPlan01', 'hasSignIn' => 'no', 'savedMethod' => 'chargeable', 'sort' => '-displayName'], $query->withoutPage());
    }

    public function test_it_drops_every_value_the_operation_does_not_allow_and_every_field_the_list_does_not_declare(): void
    {
        $query = ListReader::read(PeopleList::declaration(), [
            'standing' => 'bogus', 'planId' => 'short', 'suspended' => 'true', 'hasChatAccount' => ['yes'], 'savedMethod' => '',
            'sort' => 'age', 'cursor' => str_repeat('c', 513), 'search' => str_repeat('a', 101), 'savedViewId' => 'x', 'personId' => 'OtherOtherOtherOther01',
        ]);

        $this->assertSame([], $query->values);
    }

    public function test_a_range_of_days_keeps_each_day_that_is_one(): void
    {
        $list = new ListDeclaration('admin.things.index', 'listThings', filters: [ListFilter::days('raisedFrom', 'raisedBefore', 'Raised')]);

        $this->assertSame(['raisedFrom' => '2001-02-03'], ListReader::read($list, ['raisedFrom' => '2001-02-03', 'raisedBefore' => '2001-02-30'])->values);
    }

    public function test_a_filter_offered_only_beside_another_is_dropped_without_it_and_kept_with_it(): void
    {
        $list = new ListDeclaration('admin.things.index', 'listThings', filters: [
            ListFilter::record('course', 'Course', null),
            ListFilter::yesOrNo('courseCompleted', 'Completed it')->onlyWith('course', 'Choose a course first.'),
        ]);

        $this->assertSame([], ListReader::read($list, ['courseCompleted' => 'yes'])->values);
        $this->assertSame(['course' => 'CourseCourseCourseCou01', 'courseCompleted' => 'yes'], ListReader::read($list, ['courseCompleted' => 'yes', 'course' => 'CourseCourseCourseCou01'])->values);
    }
}
