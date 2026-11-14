<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

/**
 * A person under 18 signs in through a first-party frontend as anyone does (docs/design.md SEC-2,
 * PRM-9): no date of birth is read on the way in, and the code is given as for anybody.
 */
final class AnyAgeTest extends FrontendSignInTestCase
{
    public function test_a_person_under_eighteen_signs_in_and_is_given_a_code(): void
    {
        $young = $this->people->withSignIn(15);

        $signedIn = $this->signedIn($young);

        $this->askCode($signedIn['handle'])['response']->assertStatus(200)->assertJsonPath('secondFactorSetUpDue', false);
    }
}
