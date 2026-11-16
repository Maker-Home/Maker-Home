<?php

declare(strict_types=1);

namespace Tests\Feature\Join;

use App\Services\Purchases\PurchaseSessions;
use Illuminate\Contracts\Session\Session;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The first pages of joining online (docs/design.md MEM-4, D224), with the client faked: the plans the
 * public can buy, each with its price and one button, and one that needs approval with how to apply and
 * none; the plan's form, which asks a visitor what the operation asks and a person signed in nothing; the
 * press, which sends what was typed once, keeps the purchase's secret in the session alone and goes on to
 * the first agreement; and each refusal the operation gives, drawn in the server's words above the form.
 */
final class JoinStartTest extends JoinTestCase
{
    public function test_the_plans_page_shows_each_plan_the_public_can_buy_with_its_price_and_one_button(): void
    {
        $approval = A::id('approvalPlan');
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([
            $this->plan(['peopleCovered' => 2]),
            $this->plan(['id' => $approval, 'name' => 'Sample approved plan', 'needsApproval' => true]),
            $this->plan(['id' => A::id('deskPlan'), 'name' => 'Sample desk plan', 'publicCanBuy' => false]),
        ]));

        $page = $this->get('/join');

        $page->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $html = (string) $page->getContent();
        $this->assertInOrder($html, ['Become a member', 'Sample monthly plan', '50.00 USD a month', 'Covers 2 people in one household', 'href="/join/plans/'.$this->planId.'"', '>Choose</a>',
            'Sample approved plan', 'An admin approves each membership on this plan, so it cannot be joined online yet. Ask an admin how to apply.', 'You get your access card at an orientation']);
        $this->assertPlainPage($html);
        $this->assertStringNotContainsString('/join/plans/'.$approval, $html, 'A plan that needs approval has no button.');
        $this->assertStringNotContainsString('Sample desk plan', $html, 'A plan the public cannot buy is not drawn.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/plans'));
    }

    public function test_with_no_plan_to_join_the_page_says_to_ask_an_admin(): void
    {
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([]));

        $this->get('/join')->assertOk()->assertSee('No plan can be joined online just now. Please ask an admin how to join.')->assertDontSee('>Choose</a>', false);
    }

    public function test_the_public_menu_offers_joining_and_marks_it_on_its_pages(): void
    {
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([]));

        $html = (string) $this->get('/join')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost/join"\s+aria-current="page"\s*><span class="nav-link-title">Join</span></a>#', $html);
    }

    public function test_a_visitor_is_asked_what_the_operation_asks_and_offered_to_sign_in_first(): void
    {
        $this->api->answer('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $html = (string) $this->get('/join/plans/'.$this->planId)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();

        $this->assertInOrder($html, ['Sample monthly plan', '50.00 USD a month', 'Your details', 'Sign the agreements', 'Pay',
            'action="/join/plans/'.$this->planId.'/purchases"', 'Have an account already?', 'href="/signIn?returnTo=%2Fjoin%2Fplans%2F'.$this->planId.'"',
            'name="name"', 'name="email"', 'type="date"', 'name="dateOfBirth"', 'You can add these now, or later on your profile', 'name="phone"',
            'name="postalAddress[city]"', 'name="emergencyContact[name]"', '>Continue</button>', 'Nothing is charged yet.']);
        $this->assertPlainPage($html);
        $this->assertStringNotContainsString('type="checkbox"', $html);
        $this->assertStringNotContainsString('<script', $this->part($html, 'joinForm'), 'The form needs no script.');
    }

    public function test_a_person_signed_in_types_nothing_and_joins_as_themselves(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $html = (string) $this->get('/join/plans/'.$this->planId)->assertOk()->getContent();

        $this->assertInOrder($html, ['You join as yourself, with the details on your profile.', '>Continue</button>']);
        $this->assertStringNotContainsString('name="email"', $html);
        $this->assertStringNotContainsString('Have an account already?', $html);
    }

    public function test_a_plan_that_needs_approval_says_how_to_apply_and_draws_no_form(): void
    {
        $this->api->answer('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan(['needsApproval' => true]));

        $this->get('/join/plans/'.$this->planId)->assertOk()->assertSee('Ask an admin how to apply.')->assertDontSee('data-testid="joinForm"', false);
    }

    public function test_a_plan_the_server_does_not_give_is_not_found(): void
    {
        $this->api->answer('GET', '/api/v1/plans/'.$this->planId, 404, A::refusal('notFound', 'There is no such plan.'));

        $this->get('/join/plans/'.$this->planId)->assertNotFound();
    }

    public function test_the_press_sends_what_was_typed_once_keeps_the_secret_in_the_session_and_goes_on_to_the_first_agreement(): void
    {
        $this->api->answer('POST', '/api/v1/plans/'.$this->planId.'/purchases', 201, ['purchase' => $this->purchase('open', [self::asked()]), 'secret' => self::PURCHASE_SECRET]);
        $key = str_repeat('cd', 16);

        $sent = $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => $key, 'name' => 'Sample Visitor', 'email' => 'visitor@example.org',
            'dateOfBirth' => self::day('-34 years'), 'phone' => '', 'postalAddress' => ['lines' => ['', '', ''], 'city' => '', 'region' => '', 'postalCode' => '', 'country' => ''],
            'emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+15555550199', 'relationship' => '']]);

        $sent->assertStatus(303)->assertRedirect('/join/purchases/'.$this->purchaseId.'/agreements/liabilityWaiver/versions/3');
        $call = $this->api->callsTo('POST', '/api/v1/plans/'.$this->planId.'/purchases');
        $this->assertCount(1, $call);
        $this->assertSame(['name' => 'Sample Visitor', 'email' => 'visitor@example.org', 'emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+15555550199'], 'dateOfBirth' => self::day('-34 years')], $call[0]['body'], 'What was left empty and is only taken is left out.');
        $this->assertSame($key, $call[0]['headers']['Idempotency-Key'] ?? null);
        $kept = $this->app->make(Session::class)->get(PurchaseSessions::SESSION);
        $this->assertSame(self::PURCHASE_SECRET, $kept[$this->purchaseId]['secret'] ?? null, 'The secret is kept in the session.');
        $this->assertFalse($kept[$this->purchaseId]['onRecord']);
        $this->assertSame('visitor@example.org', $kept[$this->purchaseId]['email'] ?? null, 'The address typed is kept beside the secret.');
    }

    public function test_where_no_agreement_is_asked_the_press_goes_on_to_the_purchases_page(): void
    {
        $this->api->answer('POST', '/api/v1/plans/'.$this->planId.'/purchases', 201, ['purchase' => $this->purchase('open', [self::asked(signed: true)]), 'secret' => self::PURCHASE_SECRET]);

        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'name' => 'A', 'email' => 'a@example.org', 'dateOfBirth' => self::day('-34 years')])
            ->assertStatus(303)->assertRedirect('/join/purchases/'.$this->purchaseId);
    }

    public function test_a_person_signed_in_sends_nothing_and_is_kept_as_on_record(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', '/api/v1/plans/'.$this->planId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);

        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'email' => 'never@example.org'])->assertStatus(303);

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/plans/'.$this->planId.'/purchases')[0]['body'] ?? null, 'They join as themselves: nothing is sent.');
        $this->assertTrue($this->app->make(Session::class)->get(PurchaseSessions::SESSION)[$this->purchaseId]['onRecord']);
    }

    public function test_an_address_on_file_stops_the_form_and_offers_to_sign_in_or_have_a_link_emailed_to_it(): void
    {
        $this->api->answer('POST', '/api/v1/plans/'.$this->planId.'/purchases', 409, A::refusal('accountExists', 'An account with this email address exists already. Sign in and join as yourself.'));
        $this->api->answer('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $this->from('/join/plans/'.$this->planId)->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'name' => 'Sample Visitor', 'email' => 'taken@example.org', 'dateOfBirth' => self::day('-34 years')])
            ->assertStatus(303)->assertRedirect('/join/plans/'.$this->planId);
        $html = (string) $this->get('/join/plans/'.$this->planId)->assertOk()->getContent();

        $this->assertInOrder($html, ['An account with this email address exists already.', 'have a link emailed to that address', 'action="/signIn/linkRequest"', 'name="address" value="taken@example.org"', 'href="/signIn?returnTo=%2Fjoin%2Fplans%2F'.$this->planId.'"', '>Sign in</a>', '>Email me a link</button>', 'name="email"', 'value="taken@example.org"']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts'), 'Nothing goes on to payment.');
    }

    public function test_a_visitor_under_18_is_told_to_come_with_a_guardian_and_the_field_is_marked(): void
    {
        $this->api->answer('POST', '/api/v1/plans/'.$this->planId.'/purchases', 422, A::refusal('guardianNeeded', 'A person under 18 joins at the desk with a parent or guardian.', ['dateOfBirth' => 'Under 18.']));
        $this->api->answer('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'name' => 'Young', 'email' => 'young@example.org', 'dateOfBirth' => self::day('-10 years')]);
        $html = (string) $this->get('/join/plans/'.$this->planId)->getContent();

        $this->assertInOrder($html, ['A person under 18 joins at the desk with a parent or guardian.', 'name="dateOfBirth"', 'aria-invalid="true"', 'Under 18.']);
        $this->assertStringNotContainsString('data-testid="joinSignInWay"', $html);
    }

    public function test_a_member_already_is_told_so_with_the_way_to_their_home(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', '/api/v1/plans/'.$this->planId.'/purchases', 409, A::refusal('alreadyMember', 'You hold a membership already, so there is nothing to join.'));
        $this->api->answer('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16)]);

        $this->get('/join/plans/'.$this->planId)->assertSeeInOrder(['You hold a membership already', 'Go to your home page'], false);
    }

    public function test_a_household_too_large_and_too_many_tries_are_shown_in_the_servers_words(): void
    {
        $this->api->answer('POST', '/api/v1/plans/'.$this->planId.'/purchases', 429, A::refusal('overLimit', 'Too many tries. Wait a minute and try again.'));
        $this->api->answer('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'name' => 'A', 'email' => 'a@example.org', 'dateOfBirth' => self::day('-34 years')]);

        $this->get('/join/plans/'.$this->planId)->assertSee('Too many tries. Wait a minute and try again.');
        $this->assertNull($this->app->make(Session::class)->get(PurchaseSessions::SESSION), 'Nothing is kept of a refused start.');
    }
}
