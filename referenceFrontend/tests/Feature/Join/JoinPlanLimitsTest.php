<?php

declare(strict_types=1);

namespace Tests\Feature\Join;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * What a limited plan grants, where a visitor chooses a plan (docs/design.md MEM-3, ACC-16): under its
 * price, the areas it names and its hours put short, on the list of plans and on the plan's own page; a
 * plan that names neither says neither, as before.
 */
final class JoinPlanLimitsTest extends JoinTestCase
{
    public function test_the_plans_page_says_a_limited_plans_areas_and_hours_under_its_price_and_nothing_for_an_unlimited_one(): void
    {
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([self::limited($this->plan(['name' => 'Sample weekday plan'])), $this->plan(['id' => A::id('everyPlan'), 'name' => 'Sample open plan'])]));

        $html = (string) $this->get('/join')->assertOk()->getContent();

        $this->assertInOrder($html, ['Sample weekday plan', '$50.00', 'a month', '<p class="mb-1" data-testid="planAreas">Areas: Glass shop, Wood shop</p>',
            '<p class="mb-1" data-testid="planHours">Hours: Monday to Friday 9:00 am – 5:00 pm</p>', 'Sample open plan']);
        $this->assertSame(1, substr_count($html, 'data-testid="planAreas"'), 'A plan with no areas says none.');
        $this->assertSame(1, substr_count($html, 'data-testid="planHours"'), 'A plan with no hours says none.');
    }

    public function test_the_plans_own_page_says_its_areas_and_hours_under_its_price(): void
    {
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, self::limited($this->plan()));

        $html = (string) $this->get('/join/plans/'.$this->planId)->assertOk()->getContent();

        $this->assertInOrder($html, ['$50.00 a month', 'Areas: Glass shop, Wood shop', 'Hours: Monday to Friday 9:00 am – 5:00 pm', 'data-testid="joinForm"']);
    }

    public function test_the_own_page_of_a_plan_with_neither_says_neither(): void
    {
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());
        $open = (string) $this->get('/join/plans/'.$this->planId)->assertOk()->getContent();
        $this->assertStringNotContainsString('data-testid="planAreas"', $open);
        $this->assertStringNotContainsString('data-testid="planHours"', $open);
    }

    /**
     * A plan limited to two areas, on weekdays from nine to five.
     *
     * @param  array<string, mixed>  $plan  The plan as the API answers it.
     * @return array<string, mixed>
     */
    private static function limited(array $plan): array
    {
        $hours = array_map(static fn (string $day): array => ['dayOfWeek' => $day, 'opens' => '09:00', 'closes' => '17:00'], ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']);

        return ['areas' => [
            ['id' => A::id('laser'), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => 'Glass shop'],
            ['id' => A::id('wood'), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => 'Wood shop'],
        ], 'hours' => $hours] + $plan;
    }
}
