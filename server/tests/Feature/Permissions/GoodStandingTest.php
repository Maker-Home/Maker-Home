<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Models\People\Person;
use App\Support\Referrals\ReferralSettings;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * Good standing gives its permissions on the member's own record alone (docs/design.md PRM-1, PRM-15,
 * REF-1): a member in good standing reaches their own referral code and their own referrals, and another
 * person's, a member in good standing too, is refused exactly as an id that names nobody is.
 */
final class GoodStandingTest extends MembershipsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(ReferralSettings::ON, true);
    }

    public function test_a_member_in_good_standing_reaches_their_own_referral_code_and_referrals(): void
    {
        $member = $this->inGoodStanding();
        [, $as] = $this->signedIn(person: $member);

        $this->callOperation('PUT', '/api/v1/people/'.$member->public_id.'/referralCode', null, $as)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/referrals', null, $as)->assertStatus(200);
    }

    public function test_a_member_in_good_standing_is_refused_another_persons_as_an_id_of_nobody(): void
    {
        $member = $this->inGoodStanding();
        $other = $this->inGoodStanding();
        [, $as] = $this->signedIn(person: $member);
        $nobody = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/referrals', null, $as)->assertStatus(403);

        $this->callOperation('PUT', '/api/v1/people/'.$other->public_id.'/referralCode', null, $as)->assertStatus(403)
            ->assertJsonPath('error.message', $nobody->json('error.message'));
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/referrals', null, $as)->assertStatus(403)
            ->assertJsonPath('error.message', $nobody->json('error.message'));
    }

    /**
     * A new member in good standing.
     */
    private function inGoodStanding(): Person
    {
        return $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->sole();
    }
}
