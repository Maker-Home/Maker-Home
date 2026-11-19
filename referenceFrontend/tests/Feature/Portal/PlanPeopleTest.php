<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Support\PersonNames;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The people on a plan on the member's Billing page (docs/design.md MEM-2, D271, D273), with the client
 * faked: the payer is shown each person and each invitation with an age group and a status, the count of places
 * taken of what the plan covers, and Add a person with the organization's age groups; a member the API gives no
 * people is shown none of it; each press sends its operation once and says what was done, or shows the API's
 * refusal above the form.
 */
final class PlanPeopleTest extends PortalTestCase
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

    /**
     * The membership's people at the API.
     */
    private static function people(): string
    {
        return '/api/v1/memberships/'.A::id('membershipgood').'/people';
    }

    /**
     * A family membership as its payer reads it: a child who has not signed in, and an adult invited.
     *
     * @return array<string, mixed>
     */
    private static function family(): array
    {
        return [
            'people' => [['person' => A::personSummary('child', 'Robin Example'), 'ageBand' => 0, 'state' => 'linkSent']],
            'invitations' => [[
                'id' => A::id('invitation'), 'membershipId' => A::id('membershipgood'), 'legalName' => 'Sam Example', 'email' => 'sam@example.org',
                'ageBand' => 18, 'payer' => A::personSummary('signedIn', 'Sample Member'), 'plan' => ['id' => A::id('plan'), 'name' => 'Family'],
                'state' => 'pending', 'expiresAt' => A::MOMENT, 'createdAt' => A::MOMENT,
            ]],
        ] + self::membershipAnswer('good', 'Family');
    }

    /**
     * The plan as readPlan answers it.
     *
     * @return array<string, mixed>
     */
    private static function plan(): array
    {
        return ['id' => A::id('plan'), 'name' => 'Family', 'price' => ['amount' => 6000, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 4,
            'gracePeriodSeconds' => 604800, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT];
    }

    public function test_the_payer_sees_each_person_and_invitation_the_count_and_add_a_person_with_the_age_groups(): void
    {
        $this->signInAsMember([], [self::family()]);
        $this->api->answer('GET', '/api/v1/plans/'.A::id('plan'), 200, self::plan());

        $page = $this->get('/portal/payments')->assertOk();

        $page->assertSeeText('People on this plan (3 of 4)')->assertSeeText('Robin Example')->assertSeeText('Under 16')->assertSeeText('Link sent')
            ->assertSeeText('Comes in with you until they set up their own sign-in.')
            ->assertSeeText('Sam Example')->assertSeeText('18 and over')->assertSeeText('Invited')
            ->assertSeeText('Add a person')->assertSee('>16 to 17</option>', false)
            ->assertSee('action="http://localhost/portal/memberships/'.A::id('membershipgood').'/people/'.A::id('child').'/remove"', false)
            ->assertSee('action="http://localhost/portal/memberships/'.A::id('membershipgood').'/invitations/'.A::id('invitation').'/remove"', false);
        $this->assertSame(2, substr_count((string) $page->getContent(), '>Send again</button>'));
        $page->assertDontSee('id="sendAgain-'.A::id('child').'"', false);
        $page->assertSee('name="legalName" value="Sam Example"', false)->assertSeeText('Remove the invitation to Sam Example?');
    }

    public function test_add_a_person_asks_one_legal_name_and_no_first_or_last_name(): void
    {
        $this->signInAsMember([], [self::family()]);
        $this->api->answer('GET', '/api/v1/plans/'.A::id('plan'), 200, self::plan());

        $page = $this->get('/portal/payments')->assertOk();

        $page->assertSee('id="planPeople-legalName" name="legalName"', false)->assertSee('maxlength="'.PersonNames::MAX_LENGTH.'"', false)
            ->assertSeeText('Legal name')->assertSeeText('As their government ID shows it.')
            ->assertDontSee('name="firstName"', false)->assertDontSee('name="lastName"', false)
            ->assertDontSeeText('First name')->assertDontSeeText('Last name');
    }

    public function test_send_again_offers_an_email_only_for_a_child_never_sent_a_link(): void
    {
        $family = self::family();
        $family['people'][0]['state'] = 'added';
        $this->signInAsMember([], [$family]);
        $this->api->answer('GET', '/api/v1/plans/'.A::id('plan'), 200, self::plan());

        $this->get('/portal/payments')->assertOk()->assertSee('id="sendAgain-'.A::id('child').'"', false)
            ->assertSeeText('A child\'s email is given once. To change it later, remove them and add them again.');
    }

    public function test_a_member_the_api_gives_no_people_is_shown_none_and_the_plan_is_not_read(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);

        $this->get('/portal/payments')->assertOk()->assertDontSee('data-testid="planPeople"', false)->assertDontSeeText('Add a person');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans/'.A::id('plan')));
    }

    public function test_adding_a_child_sends_it_once_with_its_key_and_says_they_are_on_the_plan(): void
    {
        $this->signInAsMember([], [self::family()]);
        $this->api->answer('POST', self::people(), 200, self::family());
        $key = str_repeat('ab', 16);

        $this->post('/portal/memberships/'.A::id('membershipgood').'/people', ['legalName' => ' Robin Example ', 'email' => '', 'ageBand' => '0', 'idempotencyKey' => $key])
            ->assertStatus(303)->assertRedirect('http://localhost/portal/payments')->assertSessionHas('admin.done', 'Robin Example is on the plan.');

        $calls = $this->api->callsTo('POST', self::people());
        $this->assertCount(1, $calls);
        $this->assertSame(['legalName' => 'Robin Example', 'ageBand' => 0], $calls[0]['body']);
        $this->assertSame($key, $calls[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_inviting_an_adult_says_they_join_when_they_accept_and_sending_again_says_so(): void
    {
        $this->signInAsMember([], [self::family()]);
        $this->api->answer('POST', self::people(), 200, self::family());
        $this->post('/portal/memberships/'.A::id('membershipgood').'/people', ['legalName' => 'Sam Example', 'email' => 'sam@example.org', 'ageBand' => '18'])
            ->assertSessionHas('admin.done', 'Sam Example is invited. They join the plan when they accept.');
        $this->api->answer('POST', self::people(), 200, self::family());
        $this->post('/portal/memberships/'.A::id('membershipgood').'/people', ['legalName' => 'Sam Example', 'email' => 'sam@example.org', 'ageBand' => '18', 'again' => '1'])
            ->assertSessionHas('admin.done', 'The invitation to Sam Example is sent again.');
        $calls = $this->api->callsTo('POST', self::people());
        $this->assertSame(['legalName' => 'Sam Example', 'ageBand' => 18, 'email' => 'sam@example.org'], $calls[0]['body']);
        $this->assertSame(['legalName' => 'Sam Example', 'ageBand' => 18, 'email' => 'sam@example.org'], $calls[1]['body'], 'Send again carries the legal name.');
    }

    public function test_a_plan_that_is_full_is_shown_above_the_form_with_what_was_typed(): void
    {
        $this->signInAsMember([], [self::family()]);
        $this->api->answer('POST', self::people(), 409, A::refusal('householdFull', 'This plan has no place for another person. Take someone off, or change to a plan that covers more people.'));

        $this->post('/portal/memberships/'.A::id('membershipgood').'/people', ['legalName' => 'Lee Example', 'email' => '', 'ageBand' => '16'])->assertRedirect('http://localhost/portal/payments');
        $this->signInAsMember([], [self::family()]);
        $this->api->answer('GET', '/api/v1/plans/'.A::id('plan'), 200, self::plan());

        $page = $this->get('/portal/payments')->assertOk();
        $page->assertSeeText('This plan has no place for another person.')->assertSee('value="Lee Example"', false)->assertSee('value="16" selected', false);
    }

    public function test_send_again_remove_and_removing_an_invitation_each_send_their_operation(): void
    {
        $this->signInAsMember([], [self::family()]);
        $person = self::people().'/'.A::id('child');
        $this->api->answer('POST', $person.'/setUpLinks', 200, self::family());
        $this->api->answer('DELETE', $person, 200, self::family());
        $this->api->answer('DELETE', '/api/v1/membershipInvitations/'.A::id('invitation'), 204, null);
        $base = '/portal/memberships/'.A::id('membershipgood');

        $this->post($base.'/people/'.A::id('child').'/setUpLinks', ['email' => 'robin@example.org'])->assertSessionHas('admin.done', 'The link to set up their sign-in is sent.');
        $this->post($base.'/people/'.A::id('child').'/remove')->assertSessionHas('admin.done', 'They are no longer on the plan. Today is their last day on it, and they have been told.');
        $this->post($base.'/invitations/'.A::id('invitation').'/remove')->assertSessionHas('admin.done', 'The invitation is canceled, and its link no longer works.');

        $this->assertSame(['email' => 'robin@example.org'], $this->api->callsTo('POST', $person.'/setUpLinks')[0]['body']);
        $this->assertCount(1, $this->api->callsTo('DELETE', $person));
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/membershipInvitations/'.A::id('invitation')));
    }
}
