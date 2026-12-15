<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * What a limited plan grants, where a member chooses a plan to move up to (docs/design.md MEM-3, MEM-7,
 * ACC-16): under its price, the areas it names and its hours put short; a plan that names neither says
 * neither.
 */
final class PlanChoiceLimitsTest extends PortalTestCase
{
    /**
     * Give what the Billing page reads beside the record.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->givePaymentsReads();
    }

    public function test_change_plan_says_a_limited_plans_areas_and_hours_under_its_price_and_nothing_for_an_unlimited_one(): void
    {
        $this->signInAsMember([], [self::membershipResponse('good')]);
        $weekdays = array_map(static fn (string $day): array => ['dayOfWeek' => $day, 'opens' => '09:00', 'closes' => '17:00'], ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']);
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([
            self::plan('plan', 'Sample plan', 2500),
            self::plan('weekday', 'Weekday', 3000, ['areas' => [['id' => A::id('wood'), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => 'Wood shop']], 'hours' => $weekdays]),
            self::plan('family', 'Family', 4000),
        ]));

        $page = $this->get('/portal/membership/plan');

        self::assertPortalPage($page);
        $page->assertSeeInOrder(['Weekday', '$30.00 a month', 'Areas: Wood shop', 'Hours: Monday to Friday 9:00 am – 5:00 pm', 'Upgrade', 'Family', '$40.00 a month', 'Upgrade']);
        $html = (string) $page->getContent();
        $this->assertSame(1, substr_count($html, 'data-testid="planAreas"'), 'A plan with no areas says none.');
        $this->assertSame(1, substr_count($html, 'data-testid="planHours"'), 'A plan with no hours says none.');
    }

    /**
     * A plan, as listPlans gives it.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  Its name.
     * @param  int  $price  Its price, in minor units, monthly.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function plan(string $word, string $name, int $price, array $fields = []): array
    {
        return $fields + ['id' => A::id($word), 'etag' => '"rcf821743f5eba36cba4fbcbe89dc97f7"', 'name' => $name, 'price' => ['amount' => $price, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 1,
            'gracePeriodSeconds' => 604800, 'firstTermStartsAfterProgram' => null, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'areas' => [], 'hours' => []];
    }
}
