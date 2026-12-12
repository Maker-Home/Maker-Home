<?php

declare(strict_types=1);

namespace Tests\Feature\Join;

use App\Http\Controllers\Public\Join\ShowPlan;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * A referral code on the join (docs/design.md REF-1), with the client faked: a member's link carries its
 * code through the choice of a plan to the details step, where "Referral code (optional)" holds it; a code
 * typed by hand is sent with the form, once, under the form's key; nothing says whether a code is known; and
 * while the organization offers no referrals the field is not drawn and a code is dropped.
 */
final class JoinReferralTest extends JoinTestCase
{
    /** A sample code, as a member's link carries it. */
    private const string CODE = 'K7M2Q9XR';

    /**
     * Have the organization offer referrals, or not, for every read of this test.
     *
     * @param  bool  $on  Whether it offers them.
     */
    private function referrals(bool $on): void
    {
        $this->api->fallback('GET', '/api/v1/organization', 200, ['referralsOn' => $on] + A::organization('UTC'));
    }

    /**
     * What a visitor types to join.
     *
     * @param  array<string, string>  $more  More fields of the form.
     * @return array<string, string>
     */
    private static function typed(array $more = []): array
    {
        return ['idempotencyKey' => str_repeat('cd', 16), 'legalName' => 'Sample Visitor', 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org', 'dateOfBirth' => self::day('-34 years'), ...$more];
    }

    public function test_a_members_link_fills_the_field_through_the_choice_of_a_plan(): void
    {
        $this->referrals(true);
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([$this->plan()]));
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $plans = (string) $this->get('/join?referral='.self::CODE)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#href="/join/plans/'.$this->planId.'\?referral='.self::CODE.'"[^>]* data-testid="planChoose"#', $plans);

        $plan = (string) $this->get('/join/plans/'.$this->planId.'?referral='.self::CODE)->assertOk()->getContent();
        $this->assertInOrder($plan, ['href="/join?referral='.self::CODE.'"', 'name="emergencyContact[relationship]"', '>Referral code (optional)</label>',
            'id="'.ShowPlan::FORM.'-referralCode" name="referralCode"', 'value="'.self::CODE.'"', '>Continue</button>']);
        $this->assertStringNotContainsString('known', strtolower($this->part($plan, 'joinForm')), 'Nothing says whether the code is known.');
    }

    public function test_a_code_typed_by_hand_is_sent_once_with_the_forms_key(): void
    {
        $this->referrals(true);
        $this->api->respond('POST', '/api/v1/plans/'.$this->planId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);

        $this->post('/join/plans/'.$this->planId.'/purchases', self::typed(['referralCode' => ' typed2code ']))->assertStatus(303);

        $calls = $this->api->callsTo('POST', '/api/v1/plans/'.$this->planId.'/purchases');
        $this->assertCount(1, $calls);
        $this->assertSame('typed2code', $calls[0]['body']['referralCode'] ?? null);
        $this->assertSame(str_repeat('cd', 16), $calls[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_a_field_left_empty_sends_no_code(): void
    {
        $this->referrals(true);
        $this->api->respond('POST', '/api/v1/plans/'.$this->planId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);

        $this->post('/join/plans/'.$this->planId.'/purchases', self::typed(['referralCode' => '  ']))->assertStatus(303);

        $this->assertArrayNotHasKey('referralCode', (array) ($this->api->callsTo('POST', '/api/v1/plans/'.$this->planId.'/purchases')[0]['body'] ?? []));
    }

    public function test_a_person_signed_in_is_offered_the_field_and_sends_the_code(): void
    {
        // Answered first, before the one the sign-in scripts, so that the page's read and the press's are these.
        $this->api->respond('GET', '/api/v1/organization', 200, ['referralsOn' => true] + A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/organization', 200, ['referralsOn' => true] + A::organization('UTC'));
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());
        $this->api->respond('POST', '/api/v1/plans/'.$this->planId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);

        $this->assertInOrder((string) $this->get('/join/plans/'.$this->planId.'?referral='.self::CODE)->assertOk()->getContent(), ['You join as yourself', 'name="referralCode"', 'value="'.self::CODE.'"', '>Continue</button>']);
        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'referralCode' => self::CODE])->assertStatus(303);

        $this->assertSame(['referralCode' => self::CODE], $this->api->callsTo('POST', '/api/v1/plans/'.$this->planId.'/purchases')[0]['body'] ?? null);
    }

    public function test_while_the_organization_offers_no_referrals_the_field_is_not_drawn_and_a_code_is_dropped(): void
    {
        $this->referrals(false);
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([$this->plan()]));
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());
        $this->api->respond('POST', '/api/v1/plans/'.$this->planId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);

        $plans = (string) $this->get('/join?referral='.self::CODE)->assertOk()->getContent();
        $plan = (string) $this->get('/join/plans/'.$this->planId.'?referral='.self::CODE)->assertOk()->getContent();
        $this->post('/join/plans/'.$this->planId.'/purchases', self::typed(['referralCode' => self::CODE]))->assertStatus(303);

        $this->assertMatchesRegularExpression('#href="/join/plans/'.$this->planId.'"[^>]* data-testid="planChoose"#', $plans);
        $this->assertStringContainsString('name="legalName"', $plan, 'The form read is the real one.');
        $this->assertStringNotContainsString('referralCode', $plan);
        $this->assertStringNotContainsString(self::CODE, $plan);
        $this->assertArrayNotHasKey('referralCode', (array) ($this->api->callsTo('POST', '/api/v1/plans/'.$this->planId.'/purchases')[0]['body'] ?? []));
    }
}
