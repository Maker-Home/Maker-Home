<?php

declare(strict_types=1);

namespace Tests\Feature\Join;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * A plan whose first term starts after a program, where a visitor chooses a plan (docs/design.md MEM-24): under
 * its price, on the list of plans and on the plan's own page, when the first term starts, with the limit on
 * its start as the organization's read gives it where one is set, and that the person takes classes and events as
 * a member until then; a plan that names no program says nothing of it.
 */
final class JoinFirstTermTest extends JoinTestCase
{
    public function test_the_plans_page_and_the_plans_own_page_say_when_the_first_term_starts_and_a_plan_with_no_program_says_nothing(): void
    {
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([self::afterProgram($this->plan(['name' => 'Sample plan after a program'])), $this->plan(['id' => A::id('everyPlan'), 'name' => 'Sample open plan'])]));

        $html = (string) $this->get('/join')->assertOk()->getContent();

        $words = 'Your membership starts when you complete Sample orientation, or 60 days after you join at the latest. Until then you take classes and events as a member.';
        $this->assertInOrder($html, ['Sample plan after a program', '$50.00', 'a month', '<p class="mb-1" data-testid="planFirstTerm">'.$words.'</p>', 'Sample open plan']);
        $this->assertSame(1, substr_count($html, 'data-testid="planFirstTerm"'), 'A plan with no program says nothing of it.');

        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, self::afterProgram($this->plan()));
        $own = (string) $this->get('/join/plans/'.$this->planId)->assertOk()->getContent();
        $this->assertInOrder($own, ['$50.00 a month', $words, 'data-testid="joinForm"']);
    }

    public function test_with_no_limit_set_the_plan_says_the_membership_starts_when_the_program_is_completed_alone(): void
    {
        $this->api->fallback('GET', '/api/v1/organization', 200, ['firstTermStartsWithinDays' => null] + A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, self::afterProgram($this->plan()));

        $this->get('/join/plans/'.$this->planId)->assertOk()
            ->assertSee('<p class="mb-1" data-testid="planFirstTerm">Your membership starts when you complete Sample orientation. Until then you take classes and events as a member.</p>', false);
    }

    /**
     * A plan whose first term starts after the sample orientation.
     *
     * @param  array<string, mixed>  $plan  The plan as the API answers it.
     * @return array<string, mixed>
     */
    private static function afterProgram(array $plan): array
    {
        return ['firstTermStartsAfterProgram' => ['id' => A::id('orientation'), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => 'Sample orientation']] + $plan;
    }
}
