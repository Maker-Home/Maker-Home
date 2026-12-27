<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Middleware\RespondToModal;
use App\Support\PersonNames;
use App\Support\Portal\PlanPeoplePages;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\IncludedPages;
use Tests\Support\InPlace;

/**
 * The people on a plan on the member's Billing page, with the client faked: the payer is shown each person and each
 * invitation with an age group and a status, the count of places taken, and Add a person with the organization's age
 * groups, a member the API gives no people is shown none of it, and each press sends its operation once and acts in
 * place, redrawing the card (MEM-2).
 */
final class PlanPeopleTest extends PortalTestCase
{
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
     * The membership's address at the API for adding a person.
     */
    private static function addPerson(): string
    {
        return '/api/v1/memberships/'.A::id('membershipgood').'/addPerson';
    }

    /**
     * A family membership as its payer reads it: a child who has not signed in, and an adult invited.
     *
     * @return array<string, mixed>
     */
    private static function family(): array
    {
        return IncludedPages::fold([
            'people' => [['person' => A::personSummary('child', 'Robin Example'), 'ageBand' => 0, 'state' => 'linkSent']],
            'invitations' => [[
                'id' => A::id('invitation'),
                'etag' => '"r646847659376ac9947621919115813fe"', 'membershipId' => A::id('membershipgood'), 'legalName' => 'Sam Example', 'email' => 'sam@example.org',
                'ageBand' => 18, 'payer' => A::personSummary('signedIn', 'Sample Member'), 'plan' => ['id' => A::id('plan'), 'etag' => '"r346b4022060fd0a6901673e27f2d5927"', 'name' => 'Family'],
                'state' => 'pending', 'expiresAt' => A::MOMENT, 'createdAt' => A::MOMENT, 'ownMembership' => null,
            ]],
        ], ['invitations']) + self::membershipResponse('good', 'Family');
    }

    /**
     * The plan as readPlan answers it.
     *
     * @return array<string, mixed>
     */
    private static function plan(): array
    {
        return ['id' => A::id('plan'), 'etag' => '"r346b4022060fd0a6901673e27f2d5927"', 'name' => 'Family', 'price' => ['amount' => 6000, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 4,
            'gracePeriodSeconds' => 604800, 'firstTermStartsAfterProgram' => null, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'areas' => [], 'hours' => []];
    }

    public function test_the_payer_sees_each_person_and_invitation_the_count_and_add_a_person_with_the_age_groups(): void
    {
        $this->signInAsMember([], [self::family()]);
        $this->api->respond('GET', '/api/v1/plans/'.A::id('plan'), 200, self::plan());

        $page = $this->get('/portal/payments')->assertOk();

        $page->assertSeeText('People on this plan (3 of 4)')->assertSeeText('Robin Example')->assertSeeText('Under 16')->assertSeeText('Link sent')
            ->assertSeeText('Comes in with you until they set up their own sign-in.')
            ->assertSeeText('Sam Example')->assertDontSeeText('18 and over')->assertSeeText('Invited')
            ->assertSee('href="http://localhost/portal/memberships/'.A::id('membershipgood').'/people/new" data-mh-modal data-mh-target="'.PlanPeoplePages::PART.'" data-testid="addPerson">Add a person</a>', false)
            ->assertDontSee('id="addPerson-ageBand"', false)
            ->assertSee('action="http://localhost/portal/memberships/'.A::id('membershipgood').'/people/'.A::id('child').'/remove"', false)
            ->assertSee('action="http://localhost/portal/memberships/'.A::id('membershipgood').'/invitations/'.A::id('invitation').'/remove"', false);
        $this->assertSame(2, substr_count((string) $page->getContent(), '>Send again</button>'));
        $page->assertDontSee('id="sendAgain-'.A::id('child').'"', false);
        $page->assertSee('name="legalName" value="Sam Example"', false)->assertSeeText('Remove the invitation to Sam Example?');
    }

    public function test_add_a_person_is_a_form_of_its_own_that_asks_one_legal_name_an_email_and_an_age_group(): void
    {
        $this->signInAsMember([], [self::family()]);

        $page = $this->get('/portal/memberships/'.A::id('membershipgood').'/people/new')->assertOk();

        $page->assertSeeInOrder(['data-mh-modal-body', 'Add a person', 'Legal name', 'Email', 'Age group', '>16 to 17</option>', 'Cancel', 'Add'], false);
        $page->assertSee('action="http://localhost/portal/memberships/'.A::id('membershipgood').'/people"', false)->assertSee('href="http://localhost/portal/payments" data-mh-modal-close', false);
        $this->assertMatchesRegularExpression('#name="idempotencyKey" value="[0-9a-f]{32}"#', (string) $page->getContent());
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
        $this->api->respond('GET', '/api/v1/plans/'.A::id('plan'), 200, self::plan());

        $this->get('/portal/payments')->assertOk()->assertSee('href="http://localhost/portal/memberships/'.A::id('membershipgood').'/people/'.A::id('child').'/set-up-link" data-mh-modal data-mh-target="'.PlanPeoplePages::PART.'" data-testid="sendAgain">Send again</a>', false);
        $this->get('/portal/memberships/'.A::id('membershipgood').'/people/'.A::id('child').'/set-up-link')->assertOk()
            ->assertSee('action="http://localhost/portal/memberships/'.A::id('membershipgood').'/people/'.A::id('child').'/set-up-links"', false)
            ->assertSeeText('A child\'s email is given once. To change it later, remove them and add them again.');
    }

    public function test_a_member_the_api_gives_no_people_is_shown_none_and_the_plan_is_not_read(): void
    {
        $this->signInAsMember([], [self::membershipResponse('good')]);

        $this->get('/portal/payments')->assertOk()->assertDontSee('data-testid="planPeople"', false)->assertDontSeeText('Add a person');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans/'.A::id('plan')));
    }

    public function test_adding_a_child_sends_it_once_with_its_key_and_says_they_are_on_the_plan(): void
    {
        $this->signInAsMember([], [self::family()]);
        $this->api->respond('POST', self::addPerson(), 200, self::family());
        $key = str_repeat('ab', 16);

        $this->post('/portal/memberships/'.A::id('membershipgood').'/people', ['legalName' => ' Robin Example ', 'email' => '', 'ageBand' => '0', 'idempotencyKey' => $key])
            ->assertStatus(303)->assertRedirect('http://localhost/portal/payments')->assertSessionMissing('admin.done');

        $calls = $this->api->callsTo('POST', self::addPerson());
        $this->assertCount(1, $calls);
        $this->assertSame(['legalName' => 'Robin Example', 'ageBand' => 0], $calls[0]['body']);
        $this->assertSame($key, $calls[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_inviting_an_adult_says_they_join_when_they_accept_and_sending_again_says_so(): void
    {
        $this->signInAsMember([], [self::family()]);
        // Whether the address was invited is read of the plan's invitations once the person is added.
        $this->api->fallback('GET', '/api/v1/memberships/'.A::id('membershipgood').'/invitations', 200, self::family()['included']['invitations']);
        $this->api->respond('POST', self::addPerson(), 200, self::family());
        $this->post('/portal/memberships/'.A::id('membershipgood').'/people', ['legalName' => 'Sam Example', 'email' => 'sam@example.org', 'ageBand' => '18'])
            ->assertSessionHas('admin.done', 'Invitation sent');
        $this->api->respond('POST', self::addPerson(), 200, self::family());
        $this->post('/portal/memberships/'.A::id('membershipgood').'/people', ['legalName' => 'Sam Example', 'email' => 'sam@example.org', 'ageBand' => '18', 'again' => '1'])
            ->assertSessionHas('admin.done', 'Invitation sent');
        $calls = $this->api->callsTo('POST', self::addPerson());
        $this->assertSame(['legalName' => 'Sam Example', 'ageBand' => 18, 'email' => 'sam@example.org'], $calls[0]['body']);
        $this->assertSame(['legalName' => 'Sam Example', 'ageBand' => 18, 'email' => 'sam@example.org'], $calls[1]['body'], 'Send again carries the legal name.');
    }

    public function test_a_plan_that_is_full_is_shown_on_the_form_drawn_again_in_the_modal_with_what_was_typed(): void
    {
        $this->signInAsMember([], [self::family()]);
        $this->api->respond('POST', self::addPerson(), 409, A::refusal('householdFull', 'This plan has no place for another person. Take someone off, or change to a plan that covers more people.'));
        $form = 'http://localhost/portal/memberships/'.A::id('membershipgood').'/people/new';

        $this->call('POST', '/portal/memberships/'.A::id('membershipgood').'/people', ['legalName' => 'Lee Example', 'email' => '', 'ageBand' => '16'], [], [], InPlace::fromModal(url('/portal/payments')))
            ->assertRedirect($form);
        $this->signInAsMember([], [self::family()]);

        $html = (string) $this->get($form)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-mh-modal-refusal.*This plan has no place for another person\.#s', $html);
        $this->assertStringContainsString('value="Lee Example"', $html);
        $this->assertMatchesRegularExpression('#value="16" selected#', $html);
    }

    public function test_send_again_remove_and_removing_an_invitation_each_send_their_operation(): void
    {
        $this->signInAsMember([], [self::family()]);
        $person = self::people().'/'.A::id('child');
        $this->api->respond('POST', $person.'/sendSetUpLink', 200, self::family());
        $this->api->respond('DELETE', $person, 200, self::family());
        $this->api->respond('DELETE', '/api/v1/membershipInvitations/'.A::id('invitation'), 204, null);
        $base = '/portal/memberships/'.A::id('membershipgood');

        $this->post($base.'/people/'.A::id('child').'/set-up-links', ['etag' => '"rTestTag"', 'email' => 'robin@example.org'])->assertSessionHas('admin.done', 'Link sent');
        $this->post($base.'/people/'.A::id('child').'/remove', ['etag' => '"rTestTag"'])->assertSessionMissing('admin.done');
        $this->post($base.'/invitations/'.A::id('invitation').'/remove', ['etag' => '"rTestTag"'])->assertSessionMissing('admin.done');

        $this->assertSame(['email' => 'robin@example.org'], $this->api->callsTo('POST', $person.'/sendSetUpLink')[0]['body']);
        $this->assertCount(1, $this->api->callsTo('DELETE', $person));
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/membershipInvitations/'.A::id('invitation')));
    }

    public function test_each_form_carries_a_key_of_its_own_and_an_unsure_refusal_gives_its_key_back_to_that_form_alone(): void
    {
        $forms = ['sendAgainForm', 'inviteAgainForm'];
        $this->signInAsMember([], [self::family()]);
        $this->api->respond('GET', '/api/v1/plans/'.A::id('plan'), 200, self::plan());
        $first = self::keysOf((string) $this->get('/portal/payments')->assertOk()->getContent(), $forms);
        $first += self::keysOf((string) $this->get('/portal/memberships/'.A::id('membershipgood').'/people/new')->assertOk()->getContent(), ['addPersonForm']);
        $this->assertCount(3, array_unique($first), 'Three forms, three keys.');

        $this->api->respond('POST', self::people().'/'.A::id('child').'/sendSetUpLink', 503, A::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));
        $this->post('/portal/memberships/'.A::id('membershipgood').'/people/'.A::id('child').'/set-up-links', ['idempotencyKey' => $first['sendAgainForm']])->assertRedirect('http://localhost/portal/payments');
        $this->drawAfresh();
        $this->signInAsMember([], [self::family()]);
        $this->api->respond('GET', '/api/v1/plans/'.A::id('plan'), 200, self::plan());
        $html = (string) $this->get('/portal/payments')->assertOk()->getContent();
        $again = self::keysOf($html, $forms) + self::keysOf((string) $this->get('/portal/memberships/'.A::id('membershipgood').'/people/new')->assertOk()->getContent(), ['addPersonForm']);

        $this->assertSame($first['sendAgainForm'], $again['sendAgainForm'], 'The form refused gets its key back.');
        $this->assertNotContains($first['sendAgainForm'], [$again['inviteAgainForm'], $again['addPersonForm']], 'No other form carries it.');
        $this->assertStringContainsString('The system cannot answer just now.', InPlace::part($html, PlanPeoplePages::PART), 'Its refusal is drawn in the card.');
    }

    public function test_each_press_acts_in_place_redrawing_the_card_and_saying_so(): void
    {
        $base = '/portal/memberships/'.A::id('membershipgood');
        $person = self::people().'/'.A::id('child');
        $presses = [
            'Add a person' => [$base.'/people', ['legalName' => 'Lee Example', 'email' => '', 'ageBand' => '0', 'idempotencyKey' => str_repeat('ab', 16)], null],
            'Send again' => [$base.'/people/'.A::id('child').'/set-up-links', ['email' => 'robin@example.org'], 'Link sent'],
            'Remove' => [$base.'/people/'.A::id('child').'/remove', [], null],
            'Remove the invitation' => [$base.'/invitations/'.A::id('invitation').'/remove', [], null],
        ];
        $added = self::family();
        $added['people'][] = ['person' => A::personSummary('added', 'Lee Example'), 'ageBand' => 0, 'state' => 'added'];
        foreach ($presses as $press => [$address, $fields, $done]) {
            $this->drawAfresh();
            $this->signInAsMember([], [self::family()]);
            $this->api->respond('POST', self::addPerson(), 200, $added);
            $this->api->respond('POST', $person.'/sendSetUpLink', 200, self::family());
            $this->api->respond('DELETE', $person, 200, self::family());
            $this->api->respond('DELETE', '/api/v1/membershipInvitations/'.A::id('invitation'), 204, null);

            $this->call('POST', $address, [...$fields, 'etag' => '"rTestTag"'], [], [], $press === 'Add a person' ? InPlace::fromModal(url('/portal/payments')) : InPlace::pressed(PlanPeoplePages::PART, url('/portal/payments')))
                ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/payments'));
            $this->drawAfresh();
            $this->signInAsMember([], [$press === 'Add a person' ? $added : self::family()]);
            $this->api->respond('GET', '/api/v1/plans/'.A::id('plan'), 200, self::plan());
            $html = (string) $this->get('/portal/payments', InPlace::read(PlanPeoplePages::PART))->assertOk()->getContent();

            $card = InPlace::part($html, PlanPeoplePages::PART);
            $this->assertStringContainsString('Robin Example', $card, $press);
            if ($press === 'Add a person') {
                $this->assertStringContainsString('Lee Example', $card, 'The card is drawn with the person added.');
            }
            if ($done === null) {
                $this->assertStringNotContainsString('data-testid="done"', $html, $press.': the card drawn again shows it.');
            } else {
                $this->assertStringContainsString('data-mh-notice data-testid="done">'.e($done).'</div>', $html, $press);
            }
        }
    }

    /**
     * The idempotency key each form of the card carries, by its test id.
     *
     * @param  string  $html  The page.
     * @param  list<string>  $forms  The forms' test ids.
     * @return array<string, string>
     */
    private static function keysOf(string $html, array $forms): array
    {
        $keys = [];
        foreach ($forms as $form) {
            self::assertSame(1, preg_match('#data-testid="'.$form.'".*?name="idempotencyKey" value="([0-9a-f]{32})"#s', $html, $found), $form.' carries a key.');
            $keys[$form] = $found[1] ?? '';
        }

        return $keys;
    }
}
