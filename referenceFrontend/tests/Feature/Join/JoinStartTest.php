<?php

declare(strict_types=1);

namespace Tests\Feature\Join;

use App\Http\Controllers\Public\Join\JoinSteps;
use App\Http\Controllers\Public\Join\ShowPlan;
use App\Http\Controllers\Public\Join\ShowPlans;
use App\Http\Controllers\Public\Join\StartJoining;
use App\Services\Purchases\KeptPurchase;
use App\Services\Purchases\PurchaseSessions;
use Illuminate\Contracts\Session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The first pages of joining online (docs/design.md MEM-4, D224), with the client faked, under the
 * organization's name: the Become a member page, with what membership includes, the plans the public can
 * buy, each with its price as money is written, who it covers, its description as a list of text and one
 * button, a yearly plan's saving, the steps of joining and the words about membership, and one plan that
 * needs approval with how to apply and none; the plan's form, which asks a visitor what the operation asks, with the email address twice, and a
 * person signed in nothing; two addresses that differ, refused before anything is sent; the
 * press, which sends what was typed once, keeps the purchase's secret in the session alone and goes on to
 * the first agreement; and each refusal the operation gives, drawn in the server's words above the form.
 */
final class JoinStartTest extends JoinTestCase
{
    public function test_the_plans_page_shows_each_plan_the_public_can_buy_with_its_price_and_one_button(): void
    {
        $approval = A::id('approvalPlan');
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([
            $this->plan(['peopleCovered' => 2, 'description' => "For a household.\n<b>Two</b> people & their tools."]),
            $this->plan(['id' => $approval, 'name' => 'Sample approved plan', 'needsApproval' => true]),
            $this->plan(['id' => A::id('deskPlan'), 'name' => 'Sample desk plan', 'publicCanBuy' => false]),
        ]));

        $page = $this->get('/join');

        $page->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $html = (string) $page->getContent();
        $name = A::organization('UTC')['name'];
        $this->assertStringContainsString('<title>Become a member · '.$name.'</title>', $html);
        $this->assertStringContainsString('<span class="mh-header__name">'.$name.'</span>', $html);
        $this->assertStringNotContainsString('<span class="mh-header__name">MakerHome</span>', $html, 'The system\'s own name is not where the organization\'s belongs.');
        $this->assertStringNotContainsString('USD', $html);
        $this->assertStringNotContainsString('<b>Two</b>', $html, 'A description is text, never markup.');
        $this->assertSame(1, substr_count($html, 'data-testid="planDescription"'), 'A plan with no description draws none.');
        $this->assertInOrder($html, ['Become a member', 'Sample monthly plan', '$50.00', 'a month', 'Covers 2 people in one household',
            'data-testid="planDescription"', 'For a household.</span>', '&lt;b&gt;Two&lt;/b&gt; people &amp; their tools.</span>', 'href="/join/plans/'.$this->planId.'"', '>Choose Sample monthly plan</a>',
            'Sample approved plan', 'An admin approves each membership on this plan, so it cannot be joined online yet. Ask an admin how to apply.', 'Your access card is given at an orientation']);
        $this->assertPlainPage($html);
        $this->assertStringNotContainsString('/join/plans/'.$approval, $html, 'A plan that needs approval has no button.');
        $this->assertStringNotContainsString('Sample desk plan', $html, 'A plan the public cannot buy is not drawn.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/plans'));
    }

    public function test_the_plans_page_draws_what_membership_includes_the_cards_with_the_yearly_saving_the_steps_and_about_membership_in_order(): void
    {
        $this->api->respond('GET', '/api/v1/organization', 200, [
            'reasonsToJoin' => "Member prices: Classes at the member price.\nA community of makers.",
            'aboutMembership' => "## Visit first\n\nCome to an **open night** first.\n",
        ] + A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([
            $this->plan(['description' => "Come in whenever the space is open.\nCancel any time."]),
            $this->plan(['id' => A::id('yearlyPlan'), 'name' => 'Sample yearly plan', 'term' => 'yearly', 'price' => ['amount' => 50000, 'currency' => 'USD']]),
            $this->plan(['id' => A::id('familyYearly'), 'name' => 'Sample family yearly plan', 'term' => 'yearly', 'peopleCovered' => 3, 'price' => ['amount' => 75000, 'currency' => 'USD']]),
        ]));

        $html = (string) $this->get('/join')->assertOk()->getContent();

        $this->assertInOrder($html, [
            'class="mh-hero"', '<p class="mh-eyebrow">Membership</p>', '<h1 class="mh-hero__title" id="heroTitle">Become a member</h1>',
            '<h2 class="h2 mb-3" id="joinIncludes">What membership includes</h2>', 'icon-tabler-check', '<strong class="d-block">Member prices</strong>Classes at the member price.', 'icon-tabler-check', 'A community of makers.',
            '<h2 class="h2 mb-2" id="joinPlans">Plans</h2>', 'Every plan renews by itself until you cancel. A yearly plan costs less than twelve months of the monthly one.',
            'Sample monthly plan', '<span class="display-6 fw-bold">$50.00</span> <span class="text-secondary">a month</span>', 'icon-tabler-users', 'One adult',
            'data-testid="planDescription"', 'Come in whenever the space is open.</span>', 'Cancel any time.</span>', '>Choose Sample monthly plan</a>',
            'Sample yearly plan', 'data-testid="planSaving">Save 17%</span>', '$500.00', 'a year', 'One adult', '>Choose Sample yearly plan</a>',
            'Sample family yearly plan', '$750.00', 'Covers 3 people in one household', '>Choose Sample family yearly plan</a>',
            '<h2 class="h2 mb-3" id="joinHow">How joining works</h2>', 'Choose a plan</li>', 'Your details and agreements</li>',
            'Pay<br><small class="text-success fw-bold">Access to classes</small></li>', 'Orientation<br><small class="text-success fw-bold">24/7 access to the building</small></li>',
            'data-testid="plansAfter">You are a member as soon as you have paid', 'Come to one whenever suits you; until then, come in when a volunteer is there.</p>',
            'data-testid="aboutMembership"', '>Visit first</h', '<strong>open night</strong>',
        ]);
        $this->assertSame(1, substr_count($html, 'data-testid="planSaving"'), 'A yearly plan with no monthly plan of its cover shows no saving.');
        $this->assertStringNotContainsString('aria-current="step"', $this->part($html, 'joinHow'), 'No step of the page is marked.');
        $this->assertStringNotContainsString('aria-label="Choose', $html, 'The button\'s words name the plan.');
        $this->assertPlainPage($html);
    }

    public function test_with_no_reasons_to_join_and_no_words_about_membership_neither_section_is_drawn(): void
    {
        $this->api->respond('GET', '/api/v1/organization', 200, ['reasonsToJoin' => null, 'aboutMembership' => null] + A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([$this->plan()]));

        $html = (string) $this->get('/join')->assertOk()->getContent();

        $this->assertStringNotContainsString('What membership includes', $html);
        $this->assertStringNotContainsString('data-testid="aboutMembership"', $html);
        $this->assertStringNotContainsString('A yearly plan costs less', $html, 'With no yearly plan that saves, the line about the saving is left out.');
        $this->assertInOrder($html, ['Become a member', 'Plans', 'Sample monthly plan', 'How joining works', 'data-testid="plansAfter"']);
    }

    public function test_the_plans_page_reads_every_page_of_the_list(): void
    {
        $second = A::id('secondPagePlan');
        $this->api->respond('GET', '/api/v1/plans', 200, ['nextCursor' => 'second'] + A::list([$this->plan()]));
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([$this->plan(['id' => $second, 'name' => 'Sample second page plan'])]));

        $html = (string) $this->get('/join')->assertOk()->getContent();

        $this->assertStringContainsString('href="/join/plans/'.$this->planId.'"', $html);
        $this->assertStringContainsString('href="/join/plans/'.$second.'"', $html, 'A plan of the second page is drawn.');
        $calls = $this->api->callsTo('GET', '/api/v1/plans');
        $this->assertCount(2, $calls);
        $this->assertSame([ShowPlans::PAGE_SIZE, null], [(int) $calls[0]['query']['limit'], $calls[0]['query']['cursor'] ?? null], 'The first page is asked at the largest size.');
        $this->assertSame('second', $calls[1]['query']['cursor'] ?? null, 'The second is asked by the cursor the first gave.');
    }

    /**
     * Agreements that hold no membership begun today: one that holds none, and one that holds them only
     * from tomorrow.
     *
     * @return array<string, array{0: ?string}>
     */
    public static function heldFromNoneOrLater(): array
    {
        return ['holding none' => [null], 'holding from tomorrow' => ['+1 day']];
    }

    #[DataProvider('heldFromNoneOrLater')]
    public function test_where_joining_asks_no_agreement_the_steps_and_the_plans_line_leave_out_signing(?string $from): void
    {
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([$this->agreementHolding($from)]));
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([$this->plan()]));
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $plans = (string) $this->get('/join')->assertOk()->getContent();
        $plan = (string) $this->get('/join/plans/'.$this->planId)->assertOk()->getContent();

        $this->assertStringContainsString(ShowPlans::LEAD, $plans, 'An agreement that holds no membership begun today is not asked.');
        $this->assertStringNotContainsString('sign and pay', $plans);
        $this->assertInOrder($plan, ['data-testid="joinSteps"', 'aria-current="step"', 'Your details</li>', 'Pay</li>', '</ol>']);
        $this->assertStringNotContainsString(JoinSteps::DETAILS_AND_AGREEMENTS, $plan);
    }

    public function test_where_an_agreement_holds_memberships_from_today_the_plans_line_and_the_steps_name_signing(): void
    {
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([$this->agreementHolding('today')]));
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([$this->plan()]));
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $this->assertStringContainsString(ShowPlans::LEAD_SIGNING, (string) $this->get('/join')->assertOk()->getContent());
        $this->assertInOrder((string) $this->get('/join/plans/'.$this->planId)->assertOk()->getContent(), ['aria-current="step"', 'Your details and agreements</li>', 'Pay</li>']);
    }

    public function test_with_no_plan_to_join_the_page_says_to_ask_an_admin(): void
    {
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([]));

        $this->get('/join')->assertOk()->assertSee('No plan can be joined online just now. Please ask an admin how to join.')->assertDontSee('data-testid="planChoose"', false);
    }

    public function test_the_public_menu_offers_joining_and_marks_it_on_its_pages(): void
    {
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([]));

        $html = (string) $this->get('/join')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost/join"\s+aria-current="page"\s*><span class="nav-link-title">Join</span></a>#', $html);
    }

    public function test_a_visitor_is_asked_what_the_operation_asks_and_offered_to_sign_in_first(): void
    {
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan(['term' => 'yearly', 'price' => ['amount' => 50000, 'currency' => 'USD'], 'description' => "One adult.\nEvery day."]));

        $html = (string) $this->get('/join/plans/'.$this->planId)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();

        $this->assertStringContainsString('<title>Sample monthly plan · '.A::organization('UTC')['name'].'</title>', $html);
        $this->assertStringContainsString('<span class="mh-header__name">'.A::organization('UTC')['name'].'</span>', $html);
        $this->assertInOrder($html, ['Sample monthly plan', '$500.00 a year', '<p data-testid="planDescription">One adult.<br> Every day. </p>', 'Your details and agreements', 'Pay',
            'action="/join/plans/'.$this->planId.'/purchases"', 'Have an account already?', 'href="/sign-in?returnTo=%2Fjoin%2Fplans%2F'.$this->planId.'"',
            '>Legal name</label>', 'name="legalName"', 'As your government ID shows it.', '>Display name</label>', 'name="displayName"', 'Leave it empty to use your legal name.', '>Email</label>', 'name="email"', '>Confirm email</label>', 'name="emailConfirmation"', 'type="date"', 'name="dateOfBirth"', 'You can add these now, or later on your profile', 'name="phone"',
            'name="postalAddress[city]"', 'name="emergencyContact[name]"', '>Continue</button>', 'Nothing is charged yet.']);
        $this->assertPlainPage($html);
        $this->assertStringNotContainsString('type="checkbox"', $html);
        $this->assertStringNotContainsString('<script', $this->part($html, 'joinForm'), 'The form needs no script.');
    }

    public function test_two_email_addresses_that_differ_are_refused_in_place_and_nothing_is_sent(): void
    {
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'legalName' => 'Sample Visitor', 'email' => 'visitor@example.org', 'emailConfirmation' => 'visiter@example.org', 'dateOfBirth' => self::day('-34 years')])
            ->assertStatus(303)->assertRedirect('/join/plans/'.$this->planId);
        $html = (string) $this->get('/join/plans/'.$this->planId)->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/plans/'.$this->planId.'/purchases'), 'Nothing is sent to the server.');
        $this->assertInOrder($html, [StartJoining::EMAILS_DIFFER, 'value="Sample Visitor"', 'value="visitor@example.org"',
            'class="form-control is-invalid" id="'.ShowPlan::FORM.'-emailConfirmation" name="emailConfirmation"', 'value="visiter@example.org"', 'aria-invalid="true"', StartJoining::EMAILS_DIFFER]);
        $this->assertNull($this->app->make(Session::class)->get(PurchaseSessions::SESSION), 'Nothing is kept.');
        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'legalName' => 'Sample Visitor', 'email' => 'visitor@example.org', 'dateOfBirth' => self::day('-34 years')])->assertStatus(303);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/plans/'.$this->planId.'/purchases'), 'A confirmation left out does not match either.');
    }

    public function test_two_email_addresses_that_match_after_trimming_and_the_domains_case_are_sent_once_as_typed_first(): void
    {
        $this->api->respond('POST', '/api/v1/plans/'.$this->planId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);

        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'legalName' => 'Sample Visitor', 'email' => 'Visitor@Example.org', 'emailConfirmation' => ' Visitor@example.ORG ', 'dateOfBirth' => self::day('-34 years')])
            ->assertStatus(303);

        $this->assertSame(['legalName' => 'Sample Visitor', 'email' => 'Visitor@Example.org', 'dateOfBirth' => self::day('-34 years')], $this->api->callsTo('POST', '/api/v1/plans/'.$this->planId.'/purchases')[0]['body'] ?? null, 'The address is sent once, as typed first, and the confirmation never.');

        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('ef', 16), 'legalName' => 'Sample Visitor', 'email' => 'Visitor@example.org', 'emailConfirmation' => 'visitor@example.org', 'dateOfBirth' => self::day('-34 years')])->assertStatus(303);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/plans/'.$this->planId.'/purchases'), 'The part before the @ is compared as typed.');
    }

    public function test_a_person_signed_in_types_nothing_and_joins_as_themselves(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $html = (string) $this->get('/join/plans/'.$this->planId)->assertOk()->getContent();

        $this->assertInOrder($html, ['You join as yourself, with the details on your profile.', '>Continue</button>']);
        $this->assertStringNotContainsString('name="email"', $html);
        $this->assertStringNotContainsString('name="emailConfirmation"', $html, 'A person signed in is asked for no address.');
        $this->assertStringNotContainsString('Have an account already?', $html);
    }

    public function test_a_person_signed_in_whose_record_holds_no_date_of_birth_is_asked_it_and_the_press_sends_it(): void
    {
        $this->signInAsMember(['dateOfBirth' => null]);
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());
        $this->api->respond('POST', '/api/v1/plans/'.$this->planId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);

        $html = (string) $this->get('/join/plans/'.$this->planId)->assertOk()->getContent();
        $this->assertInOrder($html, ['You join as yourself', 'Date of birth', 'name="dateOfBirth"', 'Your profile does not have it yet.', '>Continue</button>']);
        $this->assertStringNotContainsString('name="email"', $html);
        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'dateOfBirth' => self::day('-40 years'), 'legalName' => 'Never Sent'])->assertStatus(303);

        $this->assertSame(['dateOfBirth' => self::day('-40 years')], $this->api->callsTo('POST', '/api/v1/plans/'.$this->planId.'/purchases')[0]['body'] ?? null, 'Only the date of birth is sent.');
    }

    public function test_a_person_signed_in_whose_record_holds_a_date_of_birth_is_asked_nothing(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $this->get('/join/plans/'.$this->planId)->assertOk()->assertDontSee('name="dateOfBirth"', false);
    }

    public function test_a_visitor_who_starts_again_on_the_plan_sends_the_earlier_joinings_secret_and_this_browser_forgets_it(): void
    {
        $earlier = A::id('earlier');
        $this->withSession([PurchaseSessions::SESSION => [$earlier => (new KeptPurchase($earlier, 'theEarlierSecretNoBrowserHolds', false, 'visitor@example.org', $this->planId))->toArray()]]);
        $this->api->respond('POST', '/api/v1/plans/'.$this->planId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);

        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'legalName' => 'Sample Visitor', 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org', 'dateOfBirth' => self::day('-34 years')])->assertStatus(303);

        $body = $this->api->callsTo('POST', '/api/v1/plans/'.$this->planId.'/purchases')[0]['body'] ?? [];
        $this->assertIsArray($body);
        $this->assertSame(['purchaseId' => $earlier, 'secret' => 'theEarlierSecretNoBrowserHolds'], $body['replacementFor'] ?? null);
        $kept = $this->app->make(Session::class)->get(PurchaseSessions::SESSION);
        $this->assertSame([$this->purchaseId], array_keys($kept), 'The earlier joining is forgotten, and the new one kept with its plan.');
        $this->assertSame($this->planId, $kept[$this->purchaseId]['planId']);
    }

    public function test_a_visitor_whose_earlier_joining_was_of_another_plan_sends_none(): void
    {
        $earlier = A::id('earlier');
        $this->withSession([PurchaseSessions::SESSION => [$earlier => (new KeptPurchase($earlier, 'theEarlierSecretNoBrowserHolds', false, 'visitor@example.org', A::id('otherPlan')))->toArray()]]);
        $this->api->respond('POST', '/api/v1/plans/'.$this->planId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);

        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'legalName' => 'Sample Visitor', 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org', 'dateOfBirth' => self::day('-34 years')])->assertStatus(303);

        $this->assertArrayNotHasKey('replacementFor', (array) ($this->api->callsTo('POST', '/api/v1/plans/'.$this->planId.'/purchases')[0]['body'] ?? []));
    }

    public function test_a_plan_that_needs_approval_says_how_to_apply_and_draws_no_form(): void
    {
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan(['needsApproval' => true]));

        $this->get('/join/plans/'.$this->planId)->assertOk()->assertSee('Ask an admin how to apply.')->assertDontSee('data-testid="joinForm"', false);
    }

    public function test_a_plan_the_server_does_not_give_is_not_found(): void
    {
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 404, A::refusal('notFound', 'There is no such plan.'));

        $this->get('/join/plans/'.$this->planId)->assertNotFound();
    }

    public function test_a_plan_the_server_refuses_draws_its_refusal_with_no_form(): void
    {
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'members.plan.view'));

        $this->get('/join/plans/'.$this->planId)->assertForbidden()->assertSeeText('You can\'t do that, or it doesn\'t exist.')->assertDontSee('data-testid="joinForm"', false);
    }

    public function test_the_press_sends_what_was_typed_once_keeps_the_secret_in_the_session_and_goes_on_to_the_first_agreement(): void
    {
        $this->api->respond('POST', '/api/v1/plans/'.$this->planId.'/purchases', 201, ['purchase' => $this->purchase('open', [self::asked()]), 'secret' => self::PURCHASE_SECRET]);
        $key = str_repeat('cd', 16);

        $sent = $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => $key, 'legalName' => 'Sample Visitor', 'displayName' => 'Sam', 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org',
            'dateOfBirth' => self::day('-34 years'), 'phone' => '', 'postalAddress' => ['lines' => ['', '', ''], 'city' => '', 'region' => '', 'postalCode' => '', 'country' => ''],
            'emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+15555550199', 'relationship' => '']]);

        $sent->assertStatus(303)->assertRedirect('/join/purchases/'.$this->purchaseId.'/agreements/liabc48a/versions/3');
        $call = $this->api->callsTo('POST', '/api/v1/plans/'.$this->planId.'/purchases');
        $this->assertCount(1, $call);
        $this->assertSame(['legalName' => 'Sample Visitor', 'displayName' => 'Sam', 'email' => 'visitor@example.org', 'emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+15555550199'], 'dateOfBirth' => self::day('-34 years')], $call[0]['body'], 'What was left empty and is only taken is left out.');
        $this->assertSame($key, $call[0]['headers']['Idempotency-Key'] ?? null);
        $kept = $this->app->make(Session::class)->get(PurchaseSessions::SESSION);
        $this->assertSame(self::PURCHASE_SECRET, $kept[$this->purchaseId]['secret'] ?? null, 'The secret is kept in the session.');
        $this->assertFalse($kept[$this->purchaseId]['onRecord']);
        $this->assertSame('visitor@example.org', $kept[$this->purchaseId]['email'] ?? null, 'The address typed is kept beside the secret.');
    }

    public function test_where_no_agreement_is_asked_the_press_goes_on_to_the_purchases_page(): void
    {
        $this->api->respond('POST', '/api/v1/plans/'.$this->planId.'/purchases', 201, ['purchase' => $this->purchase('open', [self::asked(signed: true)]), 'secret' => self::PURCHASE_SECRET]);

        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'legalName' => 'A', 'email' => 'a@example.org', 'emailConfirmation' => 'a@example.org', 'dateOfBirth' => self::day('-34 years')])
            ->assertStatus(303)->assertRedirect('/join/purchases/'.$this->purchaseId);
    }

    public function test_a_person_signed_in_sends_nothing_and_is_kept_as_on_record(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/plans/'.$this->planId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);

        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'email' => 'never@example.org'])->assertStatus(303);

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/plans/'.$this->planId.'/purchases')[0]['body'] ?? null, 'They join as themselves: nothing is sent.');
        $this->assertTrue($this->app->make(Session::class)->get(PurchaseSessions::SESSION)[$this->purchaseId]['onRecord']);
    }

    public function test_an_address_on_file_stops_the_form_and_offers_to_sign_in_or_set_a_forgotten_password(): void
    {
        $this->api->respond('POST', '/api/v1/plans/'.$this->planId.'/purchases', 409, A::refusal('accountExists', 'An account with this email address exists already. Sign in and join as yourself.'));
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $this->from('/join/plans/'.$this->planId)->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'legalName' => 'Sample Visitor', 'email' => 'taken@example.org', 'emailConfirmation' => 'taken@example.org', 'dateOfBirth' => self::day('-34 years')])
            ->assertStatus(303)->assertRedirect('/join/plans/'.$this->planId);
        $html = (string) $this->get('/join/plans/'.$this->planId)->assertOk()->getContent();

        $this->assertInOrder($html, ['An account with this email address exists already.', 'No password yet, or forgot it?', 'href="/sign-in?returnTo=%2Fjoin%2Fplans%2F'.$this->planId.'"', '>Sign in</a>', 'href="/sign-in/reset"', 'Forgot your password?</a>', 'name="email"', 'value="taken@example.org"']);
        $this->assertStringNotContainsString('/sign-in/link-request', $html);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts'), 'Nothing goes on to payment.');
    }

    public function test_a_visitor_under_18_is_told_to_come_with_a_guardian_and_the_field_is_marked(): void
    {
        $this->api->respond('POST', '/api/v1/plans/'.$this->planId.'/purchases', 422, A::refusal('guardianNeeded', 'A person under 18 joins at the desk with a parent or guardian.', ['dateOfBirth' => 'Under 18.']));
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'legalName' => 'Young', 'email' => 'young@example.org', 'emailConfirmation' => 'young@example.org', 'dateOfBirth' => self::day('-10 years')]);
        $html = (string) $this->get('/join/plans/'.$this->planId)->getContent();

        $this->assertInOrder($html, ['A person under 18 joins at the desk with a parent or guardian.', 'name="dateOfBirth"', 'aria-invalid="true"', 'Under 18.']);
        $this->assertStringNotContainsString('data-testid="joinSignInWay"', $html);
    }

    public function test_a_member_already_is_told_so_with_the_way_to_their_home(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/plans/'.$this->planId.'/purchases', 409, A::refusal('alreadyMember', 'You have a membership already, so there is nothing to join.'));
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16)]);

        $this->get('/join/plans/'.$this->planId)->assertSeeInOrder(['You have a membership already', 'Go to your home page'], false);
    }

    public function test_a_household_too_large_and_too_many_tries_are_shown_in_the_servers_words(): void
    {
        $this->api->respond('POST', '/api/v1/plans/'.$this->planId.'/purchases', 429, A::refusal('overLimit', 'Too many attempts. Wait a minute and try again.'));
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $this->post('/join/plans/'.$this->planId.'/purchases', ['idempotencyKey' => str_repeat('cd', 16), 'legalName' => 'A', 'email' => 'a@example.org', 'emailConfirmation' => 'a@example.org', 'dateOfBirth' => self::day('-34 years')]);

        $this->get('/join/plans/'.$this->planId)->assertSee('Too many attempts. Wait a minute and try again.');
        $this->assertNull($this->app->make(Session::class)->get(PurchaseSessions::SESSION), 'Nothing is kept of a refused start.');
    }
}
