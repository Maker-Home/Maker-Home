<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessions;

use App\Http\Controllers\Public\Sessions\HeldPurchases;
use App\Http\Controllers\Public\Sessions\MemberSide;
use App\Http\Controllers\Public\Sessions\NonmemberSide;
use App\Http\Controllers\Public\Sessions\PayForSessionPurchase;
use App\Http\Controllers\Public\Sessions\SignPurchaseAgreement;
use App\Http\Controllers\Public\Sessions\StartSessionPurchase;
use App\Services\Checkout\CheckoutSessions;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Contracts\Session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CheckoutWayBack;
use Tests\Support\CreditAnswers;
use Tests\Support\PricingLevelAnswers;
use Tests\Support\RefundStates;
use Tests\Support\VersionPdfs;

/**
 * The nonmember's side of a session's panel (docs/design.md EVT-4, EVT-6, D214, D243, D287), for a visitor,
 * with the client faked: the form for exactly what the session asks, the date of birth only where asked,
 * nothing of children at a session that takes no one under 18 and, where it takes a child, one line until
 * "Add a child" is pressed, and never an emergency contact; the press that holds the seats, sending what
 * was typed and nothing else, for the buyer, the buyer and their children or the children alone, a row
 * added or removed with nothing sent, and going straight to the checkout page, or completing where nothing
 * is owed; each refusal drawn in the server's words with what was typed put back; the held step,
 * with until when, each agreement for whom, offered now on its own page or later and never as a tick,
 * one that must be signed holding the button back, paying at the checkout page, which comes back to the
 * session, with a refusal of the start drawn on the step, finishing where it is free, and letting the seat go;
 * a free session with nothing to sign registered at once; the hold run out, the payment still going
 * through and a payment taken that could not be given; and the purchase's secret never in a page.
 */
final class NonmemberRegisterTest extends PortalTestCase
{
    /** The purchase's secret, as the server shows it once. */
    private const string SECRET = 'aPurchaseSecretOfAtLeastOneHundredTwentyEightBitsXyz';

    /** The session's id. */
    private string $sessionId;

    /** The purchase's id. */
    private string $purchaseId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->sessionId = A::id('event');
        $this->purchaseId = A::id('purchase');
    }

    public function test_an_event_for_adults_asks_a_name_and_an_email_and_nothing_more(): void
    {
        $this->scriptEvent(['ageLines' => [['fromAge' => 0, 'untilAge' => 18, 'line' => 'notAtAll'], ['fromAge' => 18, 'untilAge' => null, 'line' => 'alone']]]);

        $side = $this->side();

        $this->assertInOrder($side, ['<h2 class="mh-register__title" id="eventNonmemberTitle">'.e(NonmemberSide::TITLE).'</h2>', NonmemberSide::LINE, '$35.00',
            'name="idempotencyKey" value="', 'name="name"', '>Email</label>', 'name="email"', '>Confirm email</label>', 'name="emailConfirmation"', '>'.NonmemberSide::CONTINUE_PAID.'</button>', NonmemberSide::AFTER_PAID]);
        preg_match_all('#<input\b[^>]*\bname="([^"]+)"#', $side, $fields);
        $this->assertSame(['_token', 'idempotencyKey', 'name', 'email', 'emailConfirmation'], $fields[1], 'Nothing the session does not ask.');
        $this->assertStringNotContainsString('type="checkbox"', $side);
        $this->assertStringNotContainsString('child', strtolower(strip_tags($side)), 'Not a word about children at a class that takes no one under 18.');
        $this->assertStringNotContainsString('Your confirmation goes here.', $side, 'The email address has no hint.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/purchases/'.$this->purchaseId), 'No seats held, nothing read.');
    }

    public function test_an_event_that_takes_a_child_draws_one_line_and_add_a_child_draws_the_childs_fields_and_never_an_emergency_contact(): void
    {
        $this->scriptEvent(['dateOfBirthAsked' => true]);

        $side = $this->side();

        $this->assertInOrder($side, ['name="name"', 'name="email"', 'name="dateOfBirth"', 'name="childRows" value="0"', '>'.NonmemberSide::CONTINUE_PAID.'</button>', NonmemberSide::AFTER_PAID,
            'data-testid="eventChildLine"', NonmemberSide::CHILD_LINE, 'name="addChild" value="1"', '>'.NonmemberSide::ADD_CHILD.'</button>']);
        foreach (['Child\'s name', 'children[0]', 'type="checkbox"', NonmemberSide::ATTENDS_TOO, 'Emergency contact', 'emergencyContact', 'formFits.js'] as $absent) {
            $this->assertStringNotContainsString($absent, $side, 'Nothing of a child before "Add a child": '.$absent);
        }

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Parent', 'email' => 'parent@example.org', 'emailConfirmation' => 'parent@example.org', 'dateOfBirth' => '1980-04-02', 'childRows' => '0', 'addChild' => '1'])->assertStatus(303);
        $side = $this->side();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases'), 'Adding a child sends nothing.');
        $this->assertInOrder($side, ['class="visually-hidden" tabindex="-1" aria-hidden="true">'.NonmemberSide::CONTINUE_PAID.'</button>', 'value="Sample Parent"', 'value="1980-04-02"', 'name="childRows" value="1"',
            'Children attending', 'name="attends" value="1" checked', NonmemberSide::ATTENDS_TOO, 'Child\'s name', 'name="children[0][name]"', 'Child\'s date of birth', 'name="children[0][dateOfBirth]"',
            'value="remove children 0" formnovalidate="" data-mh-repeater-remove="">Remove</button>', 'value="add children" formnovalidate="" data-mh-repeater-add="">+ Add child</button>', 'data-testid="eventPurchaseButton"']);
        $this->assertSame(1, substr_count($side, 'name="dateOfBirth"'), 'The date of birth asked already is not asked again.');
        $this->assertStringNotContainsString(NonmemberSide::CHILD_LINE, $side);
        $this->assertStringNotContainsString('Emergency contact', $side);
    }

    public function test_where_no_date_of_birth_is_asked_a_parent_is_asked_theirs_only_once_a_child_is_added_and_with_script_off_remove_takes_the_row_away(): void
    {
        $this->scriptEvent();

        $this->assertStringNotContainsString('name="dateOfBirth"', $this->side());

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Parent', 'email' => 'parent@example.org', 'emailConfirmation' => 'parent@example.org', 'childRows' => '0', 'addChild' => '1'])->assertStatus(303);
        $this->assertInOrder($this->side(), [NonmemberSide::ATTENDS_TOO, 'Your date of birth', 'name="dateOfBirth"', 'name="children[0][name]"']);

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Parent', 'email' => 'parent@example.org', 'emailConfirmation' => 'parent@example.org', 'dateOfBirth' => '1980-04-02', 'childRows' => '2',
            'children' => [['name' => 'First Child', 'dateOfBirth' => '2014-01-01'], ['name' => 'Second Child', 'dateOfBirth' => '2016-01-01']], 'mhRepeater' => 'remove children 0'])->assertStatus(303);
        $side = $this->side();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases'), 'Removing a child sends nothing.');
        $this->assertInOrder($side, ['name="children[1][name]"', 'value="Second Child"', 'value="2016-01-01"']);
        $this->assertStringNotContainsString('First Child', $side);
        $this->assertStringNotContainsString('name="attends" value="1" checked', $side, 'The tick stays as it was sent: not ticked.');

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Parent', 'email' => 'parent@example.org', 'emailConfirmation' => 'parent@example.org', 'childRows' => '1', 'children' => [['name' => 'Second Child', 'dateOfBirth' => '']], 'mhRepeater' => 'remove children 0'])->assertStatus(303);
        $side = (string) preg_replace('#<template data-mh-repeater-template[^>]*>.*?</template>#s', '', $this->side());
        $this->assertSame(0, substr_count($side, 'data-testid="eventChild"'), 'The last row removed leaves none.');
        $this->assertStringNotContainsString('Second Child', $side);
    }

    public function test_a_free_event_says_register_and_that_the_confirmation_comes_by_email(): void
    {
        $this->scriptEvent(['pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null)]);

        $side = $this->side();

        $this->assertInOrder($side, ['Free', '>'.NonmemberSide::CONTINUE_FREE.'</button>', NonmemberSide::AFTER_FREE]);
        $this->assertStringNotContainsString('payment', $side);
    }

    public function test_the_press_holds_the_seats_sending_what_was_typed_and_the_held_step_says_until_when(): void
    {
        $this->scriptEvent(['agreementsAsked' => true, 'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null)]);
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, $this->started(['agreements' => [self::agreement(0)], 'price' => self::price(0)]));
        $key = $this->keyOf($this->side());

        $this->post($this->path().'/purchases', ['idempotencyKey' => $key, 'name' => 'Sample Visitor', 'email' => ' visitor@example.org ', 'emailConfirmation' => ' visitor@example.org ', 'childRows' => '0'])
            ->assertStatus(303)->assertRedirect('http://localhost'.$this->path());

        $call = $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases')[0];
        $this->assertSame(['name' => 'Sample Visitor', 'email' => 'visitor@example.org'], $call['body'], 'Only what was typed; the buyer comes, which the server takes as so.');
        $this->assertSame($key, $call['headers']['Idempotency-Key'] ?? null);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete'), 'Not completed: it asks an agreement, which the held step offers before paying.');

        $this->scriptPurchase(['agreements' => [self::agreement(0)], 'price' => self::price(0)]);
        $html = (string) $this->get($this->path())->assertOk()->getContent();
        $side = self::part($html, 'eventRegisterNonmember');

        $until = CarbonImmutable::now('UTC')->addMinutes(10)->format('g:i a');
        $this->assertInOrder($side, ['<h2 class="mh-register__title" id="eventNonmemberTitle">'.NonmemberSide::HELD_TITLE.'</h2>', 'Until '.$until.'. After that it is released for someone else.', 'Free',
            'This class requires each attendee to sign Liability waiver. Sign it now, on its own page, or later.', 'Liability waiver, for you',
            'href="/sessions/'.$this->sessionId.'/purchases/'.$this->purchaseId.'/agreements/liabilityWaiverxxxxxxx/versions/3/attendees/0" data-mh-modal="" data-mh-page="">Sign it now</a>',
            e(NonmemberSide::SIGN_LATER_WORDS), NonmemberSide::FINISH, NonmemberSide::LET_GO_BUTTON]);
        $this->assertInOrder($side, [e('We will send your confirmation to visitor@example.org. It is the only way to reach this registration.'), '>Edit</button>', NonmemberSide::FINISH]);
        $this->assertStringNotContainsString('type="checkbox"', $side, 'No tick: not for the address, and an agreement is never a tick.');
        $this->assertStringNotContainsString(self::SECRET, $html, 'The secret is never in a page.');
        $this->assertSame(self::SECRET, $this->app->make(HeldPurchases::class)->secretOf($this->sessionId, $this->purchaseId), 'It is kept on the frontend\'s own server.');
        $this->assertSame(['secret' => self::SECRET], $this->api->callsTo('GET', '/api/v1/purchases/'.$this->purchaseId)[0]['query']);
    }

    public function test_a_paid_held_seat_offers_pay_and_the_press_starts_its_checkout_which_comes_back_to_the_event(): void
    {
        $this->scriptEvent();
        $this->hold(0);
        $this->scriptPurchase();
        $side = $this->side();
        $this->assertInOrder($side, [NonmemberSide::HELD_TITLE, '$35.00', 'action="http://localhost/sessions/'.$this->sessionId.'/purchases/'.$this->purchaseId.'/checkouts"',
            'name="idempotencyKey"', 'name="shownTotal" value="3500 USD"', '>Pay $35.00</button>', NonmemberSide::LET_GO_BUTTON]);
        $this->assertStringNotContainsString('next page', $side);
        $checkoutId = A::id('checkout');
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, ['items' => [['id' => A::id('plugin'), 'etag' => '"r65ab542e0a7e53491ed2f307772c2087"', 'name' => 'Sample payments', 'presents' => 'fields', 'savesMethod' => false]]]);
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 201, $this->checkoutStarted($checkoutId));

        $this->post($this->path().'/purchases/'.$this->purchaseId.'/checkouts', ['idempotencyKey' => $this->keyOf($side), 'shownTotal' => '3500 USD'])->assertStatus(303)->assertRedirect('/checkout/'.$checkoutId);

        $call = $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0];
        $this->assertSame(['secret' => self::SECRET, 'pluginId' => A::id('plugin'), 'expectedTotal' => ['amount' => 3500, 'currency' => 'USD']], CheckoutWayBack::without($call['body']));
        $this->assertSame($this->keyOf($side), $call['headers']['Idempotency-Key'] ?? null);
        $kept = $this->app->make(Session::class)->get(CheckoutSessions::SESSION)[$checkoutId] ?? [];
        $this->assertSame(['/sessions/'.$this->sessionId, PayForSessionPurchase::BACK_LABEL], [$kept['backTo'] ?? null, $kept['backLabel'] ?? null], 'The checkout page comes back to the session.');
        $asked = array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query');
        $this->assertGreaterThanOrEqual(2, count($asked), 'The held step and its press each ask the ways to pay.');
        $this->assertSame([['use' => 'singlePayments']], array_values(array_unique($asked, SORT_REGULAR)), 'Both ask the column of the purchase\'s checkoutUse.');

        $this->scriptPurchase(['state' => 'completed', 'checkoutId' => $checkoutId]);
        $this->assertInOrder($this->side(), [NonmemberSide::DONE_TITLE, NonmemberSide::DONE_WORDS]);
    }

    public function test_while_a_check_is_asked_the_paying_form_draws_it_with_its_button_disabled_in_the_panel_and_the_press_sends_its_answer(): void
    {
        $this->api->respond('GET', '/api/v1/organization', 200, ['etag' => '"r9f7a33622f652ca94c6c670888c430a1"', ...A::organization('UTC'), 'challengeRequired' => true, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization']);
        $this->scriptEvent();
        $this->api->respond('GET', '/api/v1/checkoutState', 200, ['etag' => '"rc4a84557cacfa2b1d98dc2f8874f5228"', 'state' => 'open', 'challenge' => ['etag' => '"rda79ad26031e1febe75bb1fffd177780"', 'challengeId' => 'aChallengeId', 'parameters' => [
            'scriptUrl' => 'https://checks.example.net/api.js', 'widgetClass' => 'service-check', 'renderFunction' => 'checks.render', 'siteKey' => 'aSiteKey',
        ]], 'pausedAt' => null, 'pauseCause' => null]);
        $this->api->respond('GET', '/api/v1/frontendSignIns/challenge', 200, ['etag' => '"rd3bacb0f87c47cc46ba3169bf48a3e3a"', 'challengeId' => 'aSignInChallengeId', 'parameters' => [
            'scriptUrl' => 'https://checks.example.net/api.js', 'widgetClass' => 'service-check', 'renderFunction' => 'checks.render', 'siteKey' => 'aSiteKey', 'action' => 'signIn',
        ]]);
        $page = $this->get($this->path())->assertOk();
        $html = (string) $page->getContent();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, $this->started());
        $checkoutId = $this->scriptCheckout();

        $this->post($this->path().'/purchases', ['idempotencyKey' => $this->keyOf(self::part($html, 'eventRegisterNonmember')), 'name' => 'Sample Visitor', 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org', 'challengeAnswer' => 'aChallengeId.aToken'])
            ->assertRedirect('/checkout/'.$checkoutId);

        $side = self::part($html, 'eventRegisterNonmember');
        $this->assertInOrder($side, ['data-mh-challenge="aChallengeId"', '&quot;siteKey&quot;:&quot;aSiteKey&quot;', 'disabled="" data-mh-challenge-send="aChallengeId" data-testid="eventPurchaseButton"']);
        $this->assertStringNotContainsString('data-mh-modal-body', $html, 'The session\'s page is a page of its own and draws the check itself.');
        $this->assertStringContainsString('data-mh-challenge-answer="aSignInChallengeId"', $html, 'The panel\'s sign-in form draws a check of its own, answered apart from the payment\'s.');
        $this->assertStringContainsString("script-src 'self' https://checks.example.net", (string) $page->headers->get('Content-Security-Policy'));
        $this->assertSame('aChallengeId.aToken', $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0]['body']['challengeAnswer'] ?? null);
    }

    public function test_continue_to_payment_lands_on_the_checkout_page_with_nothing_between_and_coming_back_unpaid_draws_the_held_step_with_pay(): void
    {
        $this->scriptEvent();
        $key = $this->keyOf($this->side());
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, $this->started());
        $checkoutId = $this->scriptCheckout();

        $this->post($this->path().'/purchases', ['idempotencyKey' => $key, 'name' => 'Sample Visitor', 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org'])
            ->assertStatus(303)->assertRedirect('/checkout/'.$checkoutId);

        $this->assertSame(['name' => 'Sample Visitor', 'email' => 'visitor@example.org'], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases')[0]['body']);
        $call = $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0];
        $this->assertSame(['secret' => self::SECRET, 'pluginId' => A::id('plugin'), 'expectedTotal' => ['amount' => 3500, 'currency' => 'USD']], CheckoutWayBack::without($call['body']));
        $checkoutKey = $call['headers']['Idempotency-Key'] ?? '';
        $this->assertMatchesRegularExpression('#^[0-9a-f]{32}$#', $checkoutKey);
        $this->assertNotSame($key, $checkoutKey, 'The checkout has a key of its own, made from the form\'s.');
        $kept = $this->app->make(Session::class)->get(CheckoutSessions::SESSION)[$checkoutId] ?? [];
        $this->assertSame(['/sessions/'.$this->sessionId, PayForSessionPurchase::BACK_LABEL], [$kept['backTo'] ?? null, $kept['backLabel'] ?? null], 'The checkout page comes back to the session.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete'));

        $this->scriptPurchase(['checkoutId' => $checkoutId]);
        $side = $this->side();
        $this->assertInOrder($side, [NonmemberSide::HELD_TITLE, '$35.00', '>Pay $35.00</button>', NonmemberSide::LET_GO_BUTTON]);
        $this->assertStringNotContainsString('name="email"', $side, 'Not the form again.');
    }

    public function test_a_refused_start_of_the_checkout_after_the_press_draws_the_held_step_in_the_servers_words(): void
    {
        $this->scriptEvent();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, $this->started());
        $this->scriptPurchase();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, ['items' => [['id' => A::id('plugin'), 'etag' => '"r65ab542e0a7e53491ed2f307772c2087"', 'name' => 'Sample payments', 'presents' => 'fields', 'savesMethod' => false]]]);
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 409, A::refusal('paymentUnderWay', 'A payment for this is going through already.'));

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Visitor', 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org'])->assertRedirect('http://localhost'.$this->path());

        $this->assertInOrder($this->side(), [NonmemberSide::HELD_TITLE, 'A payment for this is going through already.', '>Pay $35.00</button>']);
    }

    public function test_back_from_a_payment_dropped_or_turned_back_the_seat_is_still_held_and_pay_is_offered_again(): void
    {
        $this->scriptEvent();
        $this->hold(0);
        $this->scriptPurchase(['checkoutId' => A::id('checkout')]);

        $this->assertInOrder($this->side(), [NonmemberSide::HELD_TITLE, '>Pay $35.00</button>']);
    }

    public function test_a_refused_start_of_the_checkout_comes_back_to_the_held_step_in_the_servers_words(): void
    {
        $this->scriptEvent();
        $this->hold(0);
        $this->scriptPurchase();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, ['items' => [['id' => A::id('plugin'), 'etag' => '"r65ab542e0a7e53491ed2f307772c2087"', 'name' => 'Sample payments', 'presents' => 'fields', 'savesMethod' => false]]]);
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 409, A::refusal('paymentUnderWay', 'A payment for this is going through already.'));

        $this->post($this->path().'/purchases/'.$this->purchaseId.'/checkouts', ['idempotencyKey' => str_repeat('f', 32), 'shownTotal' => '3500 USD'])->assertRedirect($this->path());

        $this->assertInOrder($this->side(), [NonmemberSide::HELD_TITLE, 'A payment for this is going through already.', '>Pay $35.00</button>']);
    }

    public function test_pay_for_a_purchase_this_browser_does_not_hold_starts_nothing(): void
    {
        $this->scriptEvent();

        $this->post($this->path().'/purchases/'.$this->purchaseId.'/checkouts', ['idempotencyKey' => str_repeat('f', 32), 'shownTotal' => '3500 USD'])->assertRedirect($this->path());

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts'));
    }

    public function test_a_parent_registers_themselves_and_their_children_with_their_date_of_birth_and_empty_rows_left_out(): void
    {
        $this->scriptEvent();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, $this->started(['quantity' => 2]));
        $this->scriptCheckout();

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Parent', 'email' => 'parent@example.org', 'emailConfirmation' => 'parent@example.org', 'dateOfBirth' => '1980-04-02',
            'attends' => '1', 'childRows' => '2', 'children' => [['name' => 'Sample Child', 'dateOfBirth' => '2015-06-01'], ['name' => '', 'dateOfBirth' => '']]])->assertStatus(303);

        $this->assertSame(['name' => 'Sample Parent', 'email' => 'parent@example.org', 'dateOfBirth' => '1980-04-02', 'children' => [['name' => 'Sample Child', 'dateOfBirth' => '2015-06-01']]],
            $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases')[0]['body']);
    }

    public function test_a_parent_registers_only_their_child(): void
    {
        $this->scriptEvent();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, $this->started());
        $this->scriptCheckout();

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Parent', 'email' => 'parent@example.org', 'emailConfirmation' => 'parent@example.org', 'dateOfBirth' => '1980-04-02',
            'childRows' => '1', 'children' => [['name' => 'Sample Child', 'dateOfBirth' => '2015-06-01']]])->assertStatus(303);

        $body = $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases')[0]['body'];
        $this->assertIsArray($body);
        $this->assertFalse($body['attends'], 'The tick "I am coming too" was not sent.');
        $this->assertArrayNotHasKey('guestCount', $body, 'A buyer who does not attend brings nobody.');
        $this->assertSame([['name' => 'Sample Child', 'dateOfBirth' => '2015-06-01']], $body['children']);
    }

    public function test_a_buyer_who_does_not_attend_and_names_no_child_is_refused_on_the_side_and_nothing_is_sent(): void
    {
        $this->scriptEvent();

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Parent', 'email' => 'parent@example.org', 'emailConfirmation' => 'parent@example.org', 'childRows' => '1', 'children' => [['name' => '', 'dateOfBirth' => '']]])->assertStatus(303);
        $side = $this->side();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases'));
        $this->assertStringContainsString(StartSessionPurchase::NO_CHILD, $side);
        $this->assertStringContainsString('value="Sample Parent"', $side, 'What was typed is put back.');
        $this->assertStringContainsString('value="add children" formnovalidate="" data-mh-repeater-add="">+ Add child</button>', $side, 'The empty row is not drawn again; + Add child is.');
        $this->assertStringNotContainsString('name="attends" value="1" checked', $side);
    }

    public function test_with_script_off_add_child_draws_one_more_row_with_what_was_typed_and_sends_nothing(): void
    {
        $this->scriptEvent();

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Parent', 'email' => 'parent@example.org', 'emailConfirmation' => 'parent@example.org', 'attends' => '1',
            'childRows' => '1', 'children' => [['name' => 'Sample Child', 'dateOfBirth' => '2015-06-01']], 'mhRepeater' => 'add children'])->assertStatus(303);
        $side = $this->side();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases'));
        $this->assertInOrder($side, ['value="Sample Parent"', 'name="attends" value="1" checked', 'Child\'s name', 'value="Sample Child"', 'value="2015-06-01"', 'Child\'s name', 'name="children[1][name]"', 'value=""']);
    }

    public function test_the_rows_left_after_a_child_is_removed_in_place_are_sent_in_order_so_a_refused_field_marks_its_row(): void
    {
        $this->scriptEvent();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 400, A::refusal('invalidArgument', 'Some fields aren\'t valid. Check them and try again.', ['children.1.dateOfBirth' => 'Give a day of birth under 18 years ago.']));

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Parent', 'email' => 'parent@example.org', 'emailConfirmation' => 'parent@example.org', 'dateOfBirth' => '1980-04-02',
            'attends' => '1', 'childRows' => '1', 'children' => [0 => ['name' => 'First Child', 'dateOfBirth' => '2014-01-01'], 2 => ['name' => '', 'dateOfBirth' => ''], 3 => ['name' => 'Second Child', 'dateOfBirth' => '1990-01-01']]])->assertStatus(303);

        $this->assertSame([['name' => 'First Child', 'dateOfBirth' => '2014-01-01'], ['name' => 'Second Child', 'dateOfBirth' => '1990-01-01']],
            $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases')[0]['body']['children'] ?? null);
        $this->assertMatchesRegularExpression('#name="children\[1\]\[dateOfBirth\]"\s+value="1990-01-01"[^>]*aria-invalid="true"#', $this->side(), 'The refused field is marked on its row.');
    }

    public function test_a_refusal_is_drawn_in_the_servers_words_with_the_field_marked_and_what_was_typed_put_back(): void
    {
        $this->scriptEvent();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 400, A::refusal('invalidArgument', 'Some fields aren\'t valid. Check them and try again.', ['email' => 'Give an email address that can receive mail.']));

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Visitor', 'email' => 'not an address', 'emailConfirmation' => 'not an address'])->assertStatus(303);
        $side = $this->side();

        $this->assertInOrder($side, ['data-testid="eventNonmemberRefused"', 'Check them and try again.', 'value="Sample Visitor"', 'class="form-control is-invalid" id="startPurchase-email" name="email"', 'value="not an address"', 'Give an email address that can receive mail.']);
        $this->assertNull($this->app->make(HeldPurchases::class)->find($this->sessionId), 'Nothing is held.');
    }

    public function test_an_address_refused_is_said_in_the_servers_words_at_the_top_and_at_the_email_and_nothing_more(): void
    {
        $this->scriptEvent();
        $words = "We can't register this address online. Please contact us.";
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 422, A::refusal('emailRefused', $words, ['email' => $words]));

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Visitor', 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org'])->assertStatus(303);
        $side = $this->side();

        $this->assertInOrder($side, ['data-testid="eventNonmemberRefused"', $words, 'value="Sample Visitor"', 'class="form-control is-invalid" id="startPurchase-email" name="email"', 'value="visitor@example.org"', $words]);
        $this->assertSame(2, substr_count($side, 'register this address online'), 'The words are said at the top and at the email, and nothing else is said of it.');
    }

    public function test_a_full_event_is_refused_in_the_servers_words(): void
    {
        $this->scriptEvent();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 409, A::refusal('sessionFull', 'This session is full.'));

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Visitor', 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org'])->assertStatus(303);

        $this->assertStringContainsString('This session is full.', $this->side());
    }

    public function test_where_the_event_takes_guests_a_visitor_chooses_how_many_people_they_bring_and_they_are_sent(): void
    {
        $this->scriptEvent(['guestLimit' => 3, 'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null)]);

        $side = $this->side();

        $this->assertInOrder($side, ['People you are bringing', '<option value="3"', 'Each takes a seat. We do not need their names.']);
        $this->assertStringNotContainsString('guest', strtolower(strip_tags($side)), 'A nonmember\'s side never says guest.');
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, $this->started(['price' => self::price(0), 'quantity' => 3]));
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete', 200, $this->purchase(['state' => 'completed', 'price' => self::price(0)]));
        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Visitor', 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org', 'guestCount' => '2'])->assertStatus(303);

        $this->assertSame(2, $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases')[0]['body']['guestCount'] ?? null);
    }

    public function test_a_free_event_with_nothing_to_sign_is_completed_by_the_press_with_nothing_between(): void
    {
        $this->scriptEvent(['pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null)]);
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, $this->started(['price' => self::price(0)]));
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete', 200, $this->purchase(['state' => 'completed', 'price' => self::price(0)]));

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Visitor', 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org'])->assertStatus(303)->assertRedirect('http://localhost'.$this->path());

        $call = $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete')[0];
        $this->assertSame(['secret' => self::SECRET], $call['body']);
        $this->assertNotSame(str_repeat('a', 32), $call['headers']['Idempotency-Key'] ?? null, 'Completing has a key of its own, made from the form\'s.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts'), 'Nothing to pay, no checkout.');
        $this->scriptPurchase(['state' => 'completed', 'price' => self::price(0)]);
        $this->assertInOrder($this->side(), [NonmemberSide::DONE_TITLE, 'Open the email we sent to visitor@example.org.']);
    }

    public function test_a_held_seat_with_an_address_typed_asks_no_tick_and_finishes_or_pays_at_the_press(): void
    {
        $this->scriptEvent(['pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null)]);
        $this->withSession([HeldPurchases::SESSION => [$this->sessionId => ['purchaseId' => $this->purchaseId, 'secret' => self::SECRET, 'children' => 0, 'email' => 'visitor@example.org']]]);
        $this->scriptPurchase(['price' => self::price(0)]);
        $side = $this->side();
        $this->assertInOrder($side, [NonmemberSide::HELD_TITLE, e('We will send your confirmation to visitor@example.org.'), NonmemberSide::FINISH]);
        $this->assertStringNotContainsString('This address is right', $side);
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete', 200, $this->purchase(['state' => 'completed', 'price' => self::price(0)]));

        $this->post($this->path().'/purchases/'.$this->purchaseId.'/completion', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('c', 32)])->assertStatus(303);

        $this->assertSame(['secret' => self::SECRET], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete')[0]['body'], 'Only the secret: the call takes nothing for a tick.');
    }

    public function test_finishing_sends_the_tag_the_held_side_was_drawn_with_and_a_change_made_since_is_drawn_in_the_side(): void
    {
        $changed = 'Someone changed this since you opened it. Open it again and make your change there.';
        $this->scriptEvent(['pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null)]);
        $this->withSession([HeldPurchases::SESSION => [$this->sessionId => ['purchaseId' => $this->purchaseId, 'secret' => self::SECRET, 'children' => 0, 'email' => 'visitor@example.org']]]);
        $this->scriptPurchase(['price' => self::price(0)]);
        $tag = $this->purchase(['price' => self::price(0)])['etag'];
        $side = $this->side();
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete', 412, A::refusal('changedSinceRead', $changed));

        $this->post($this->path().'/purchases/'.$this->purchaseId.'/completion', ['etag' => $tag, 'idempotencyKey' => str_repeat('c', 32)])->assertStatus(303);
        $again = $this->side();

        $hidden = '<input type="hidden" name="etag" value="'.e($tag).'">';
        $this->assertStringContainsString($hidden, $side);
        $this->assertSame($tag, $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete')[0]['headers']['If-Match'] ?? null);
        $this->assertInOrder($again, [$changed, NonmemberSide::FINISH]);
        $this->assertStringContainsString($hidden, $again, 'The side is drawn again, its forms keeping the tag they were sent with.');
    }

    public function test_two_email_addresses_that_differ_are_refused_in_place_and_nothing_is_sent(): void
    {
        $this->scriptEvent();

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Visitor', 'email' => 'visitor@example.org', 'emailConfirmation' => 'visiter@example.org'])
            ->assertStatus(303)->assertRedirect('http://localhost'.$this->path());
        $side = $this->side();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases'), 'Nothing is sent to the server.');
        $this->assertInOrder($side, ['data-testid="eventNonmemberRefused"', StartSessionPurchase::EMAILS_DIFFER, 'value="Sample Visitor"', 'value="visitor@example.org"',
            'class="form-control is-invalid" id="startPurchase-emailConfirmation" name="emailConfirmation"', 'value="visiter@example.org"', StartSessionPurchase::EMAILS_DIFFER]);
        $this->assertNull($this->app->make(HeldPurchases::class)->find($this->sessionId), 'Nothing is held.');
        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Visitor', 'email' => 'visitor@example.org'])->assertStatus(303);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases'), 'A confirmation left out does not match either.');
    }

    public function test_two_email_addresses_that_match_after_trimming_and_the_domains_case_go_on_to_payment(): void
    {
        $this->scriptEvent();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, $this->started());
        $checkoutId = $this->scriptCheckout();

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Visitor', 'email' => ' Visitor@Example.org', 'emailConfirmation' => 'Visitor@example.ORG '])
            ->assertStatus(303)->assertRedirect('/checkout/'.$checkoutId);

        $this->assertSame(['name' => 'Sample Visitor', 'email' => 'Visitor@Example.org'], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases')[0]['body'], 'The address is sent once, as typed first, and the confirmation never.');

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('b', 32), 'name' => 'Sample Visitor', 'email' => 'Visitor@example.org', 'emailConfirmation' => 'visitor@example.org'])->assertStatus(303);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases'), 'The part before the @ is compared as typed.');
    }

    public function test_a_registration_made_is_said_again_on_a_reload_for_a_while_and_register_someone_else_forgets_it_with_its_checkouts(): void
    {
        $this->scriptEvent(['pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null)]);
        $this->withSession([
            HeldPurchases::SESSION => [$this->sessionId => ['purchaseId' => $this->purchaseId, 'secret' => self::SECRET, 'children' => 0, 'email' => 'visitor@example.org']],
            CheckoutSessions::SESSION => ['checkoutOne' => ['id' => 'checkoutOne', 'secret' => 'checkoutSecret', 'presentation' => null, 'returnState' => null, 'backTo' => '/sessions/'.$this->sessionId, 'backLabel' => PayForSessionPurchase::BACK_LABEL]],
        ]);
        $this->scriptPurchase(['state' => 'completed', 'price' => self::price(0)]);

        $this->assertInOrder($this->side(), [NonmemberSide::DONE_TITLE, 'Open the email we sent to visitor@example.org.', NonmemberSide::AGAIN_BUTTON]);
        $side = $this->side();
        $this->assertInOrder($side, [NonmemberSide::DONE_TITLE, 'Open the email we sent to visitor@example.org.']);
        $this->assertSame(1, substr_count($side, 'You are registered'), 'Once paid, the side says it once, in its head.');
        $this->assertNotNull($this->app->make(HeldPurchases::class)->find($this->sessionId));

        $this->post($this->path().'/purchases/'.$this->purchaseId.'/done')->assertRedirect('http://localhost'.$this->path());

        $this->assertNull($this->app->make(HeldPurchases::class)->find($this->sessionId), 'Forgotten at once.');
        $this->assertSame([], $this->app->make(Session::class)->get(CheckoutSessions::SESSION), 'Its checkouts go with it.');
        $this->assertStringContainsString('name="email"', $this->side(), 'The form is drawn again.');
    }

    public function test_a_registration_made_is_forgotten_once_its_while_is_past(): void
    {
        $this->scriptEvent();
        $this->withSession([HeldPurchases::SESSION => [$this->sessionId => ['purchaseId' => $this->purchaseId, 'secret' => self::SECRET, 'children' => 0, 'email' => null, 'settledAt' => CarbonImmutable::now('UTC')->getTimestamp() - HeldPurchases::SETTLED_SECONDS]]]);
        $this->scriptPurchase(['state' => 'completed']);

        $this->assertStringContainsString('name="email"', $this->side());
        $this->assertNull($this->app->make(HeldPurchases::class)->find($this->sessionId));
    }

    public function test_change_it_lets_the_seats_go_and_draws_the_form_with_the_address_put_back(): void
    {
        $this->scriptEvent();
        $this->withSession([HeldPurchases::SESSION => [$this->sessionId => ['purchaseId' => $this->purchaseId, 'secret' => self::SECRET, 'children' => 0, 'email' => 'visitor@example.org']]]);
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/cancel', 200, $this->purchase(['state' => 'canceled', 'canceledAt' => A::MOMENT]));

        $this->post($this->path().'/purchases/'.$this->purchaseId.'/address', ['etag' => '"rTestTag"'])->assertRedirect('http://localhost'.$this->path());

        $this->assertSame(['secret' => self::SECRET], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/cancel')[0]['body']);
        $this->assertNull($this->app->make(HeldPurchases::class)->find($this->sessionId));
        $this->assertStringContainsString('value="visitor@example.org"', $this->side(), 'The address is put back to be corrected.');
    }

    public function test_pay_on_a_held_seat_with_an_address_typed_starts_the_checkout_with_no_tick(): void
    {
        $this->scriptEvent();
        $this->withSession([HeldPurchases::SESSION => [$this->sessionId => ['purchaseId' => $this->purchaseId, 'secret' => self::SECRET, 'children' => 0, 'email' => 'visitor@example.org']]]);
        $checkoutId = $this->scriptCheckout();

        $this->post($this->path().'/purchases/'.$this->purchaseId.'/checkouts', ['idempotencyKey' => str_repeat('d', 32), 'shownTotal' => '3500 USD'])->assertStatus(303)->assertRedirect('/checkout/'.$checkoutId);

        $this->assertSame(['secret' => self::SECRET, 'pluginId' => A::id('plugin'), 'expectedTotal' => ['amount' => 3500, 'currency' => 'USD']], CheckoutWayBack::without($this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0]['body']));
    }

    public function test_a_press_while_this_browser_keeps_a_purchase_for_the_event_sends_it_as_the_one_replaced(): void
    {
        $this->scriptEvent();
        $this->hold(0);
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, $this->started());
        $this->scriptCheckout();

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Visitor', 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org'])->assertStatus(303);

        $this->assertSame(['purchaseId' => $this->purchaseId, 'secret' => self::SECRET], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases')[0]['body']['replacementFor'] ?? null);
    }

    public function test_an_old_signing_step_address_naming_a_key_answers_a_permanent_redirect_to_the_event(): void
    {
        $old = $this->path().'/purchases/'.$this->purchaseId.'/agreements/liabilityWaiver/versions/3/attendees/1';

        $this->get($old)->assertStatus(301)->assertRedirect('/sessions/'.$this->sessionId);
        $this->post($old.'/signature', ['nameAsSigned' => 'Sample Parent'])->assertStatus(301)->assertRedirect('/sessions/'.$this->sessionId);
    }

    public function test_an_agreements_page_draws_its_version_as_typed_reading_no_mark_or_with_the_marks(): void
    {
        $this->scriptEvent(['agreementsAsked' => true]);
        $this->hold(1);
        $this->scriptPurchase(['agreements' => [self::agreement(0), self::agreement(1)], 'price' => self::price(0)]);
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3', 200, A::agreementVersion('liabilityWaiver', 3, "# not a heading\n- not a list\n*not emphasis*"));
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3', 200, A::agreementVersion('liabilityWaiver', 3, "# A heading\n- An item\n*emphasis*", 'marks'));
        $url = $this->path().'/purchases/'.$this->purchaseId.'/agreements/'.A::id('liabilityWaiver').'/versions/3/attendees/0';

        $plain = (string) $this->get($url)->assertOk()->getContent();
        $marks = (string) $this->get($url)->assertOk()->getContent();

        $this->assertInOrder($plain, ['<p class=""># not a heading</p>', '<p class="">- not a list</p>', '<p class="mb-0">*not emphasis*</p>']);
        $this->assertStringNotContainsString('<em>', $plain, 'A version kept as typed reads no mark.');
        $this->assertInOrder($marks, ['<h3 class="mt-3">A heading</h3>', '<li>An item</li>', '<em>emphasis</em>']);
    }

    public function test_an_agreements_page_of_a_version_given_as_a_pdf_draws_its_title_size_and_link_above_the_form(): void
    {
        $this->scriptEvent(['agreementsAsked' => true]);
        $this->hold(1);
        $this->scriptPurchase(['agreements' => [self::agreement(0), self::agreement(1)], 'price' => self::price(0)]);
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3', 200, A::agreementVersion('liabilityWaiver', 3, '', 'pdf', [...VersionPdfs::fields(), 'title' => 'Pelican release']));

        $html = (string) $this->get($this->path().'/purchases/'.$this->purchaseId.'/agreements/'.A::id('liabilityWaiver').'/versions/3/attendees/0')->assertOk()->getContent();

        VersionPdfs::assertDrawn($html, A::id('liabilityWaiver'), 3, 'Pelican release');
        $this->assertInOrder($html, ['data-testid="openVersionPdf"', 'data-testid="purchaseAgreementForm"', '>Sign</button>']);
    }

    public function test_an_agreement_signed_now_is_signed_on_its_own_page_and_the_panel_then_says_signed(): void
    {
        $this->scriptEvent(['agreementsAsked' => true]);
        $this->hold(1);
        $this->scriptPurchase(['agreements' => [self::agreement(0), self::agreement(1)], 'price' => self::price(0)]);
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3', 200, self::version());

        $page = $this->get($this->path().'/purchases/'.$this->purchaseId.'/agreements/liabilityWaiverxxxxxxx/versions/3/attendees/1');

        $page->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $html = (string) $page->getContent();
        $this->assertInOrder($html, ['data-mh-modal-body', 'href="/sessions/'.$this->sessionId.'"', 'Back to the session', 'Liability waiver', 'You sign this for your child, as their parent or guardian.',
            'I take part at my own risk.</p>', 'action="http://localhost/sessions/'.$this->sessionId.'/purchases/'.$this->purchaseId.'/agreements/liabilityWaiverxxxxxxx/versions/3/attendees/1/signature"',
            'name="nameAsSigned"', '>Sign</button>']);
        $this->assertStringNotContainsString(self::SECRET, $html);

        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/agreementSignatures', 200, $this->purchase(['agreements' => [self::agreement(0), self::agreement(1, true)]]));
        $this->post($this->path().'/purchases/'.$this->purchaseId.'/agreements/liabilityWaiverxxxxxxx/versions/3/attendees/1/signature', ['idempotencyKey' => str_repeat('b', 32), 'nameAsSigned' => 'Sample Parent'])
            ->assertRedirect('http://localhost'.$this->path());

        $call = $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/agreementSignatures')[0];
        $this->assertSame(['secret' => self::SECRET, 'documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'nameAsSigned' => 'Sample Parent', 'attendee' => 1], $call['body']);
        $this->assertSame(str_repeat('b', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->scriptPurchase(['agreements' => [self::agreement(0), self::agreement(1, true)], 'price' => self::price(0)]);
        $html = (string) $this->get($this->path())->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="done">'.SignPurchaseAgreement::DONE, $html, 'What the press did is the page\'s notice.');
        $this->assertInOrder(self::part($html, 'eventRegisterNonmember'), ['Liability waiver, for you', 'Sign it now', 'Liability waiver, for your child', 'data-testid="eventPurchaseAgreementSigned">Signed']);
    }

    public function test_a_refused_signature_goes_back_to_its_page_with_the_servers_words(): void
    {
        $this->scriptEvent(['agreementsAsked' => true]);
        $this->hold(0);
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/agreementSignatures', 409, A::refusal('versionNotCurrent', 'A newer version of this agreement is out. Sign that one.'));
        $path = $this->path().'/purchases/'.$this->purchaseId.'/agreements/liabilityWaiverxxxxxxx/versions/3/attendees/0';

        $this->post($path.'/signature', ['idempotencyKey' => str_repeat('b', 32), 'nameAsSigned' => 'Sample Visitor'])->assertRedirect('http://localhost'.$path);
        $this->scriptPurchase(['agreements' => [self::agreement(0)]]);
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3', 200, self::version());

        $this->get($path)->assertOk()->assertSeeInOrder(['You sign this for you.', 'A newer version of this agreement is out. Sign that one.', 'value="Sample Visitor"'], false);
    }

    public function test_an_agreement_the_purchase_does_not_ask_is_not_found_and_with_no_seats_held_the_page_goes_back_to_the_event(): void
    {
        $this->scriptEvent();
        $path = $this->path().'/purchases/'.$this->purchaseId.'/agreements/liabilityWaiverxxxxxxx/versions/3/attendees/2';

        $this->get($path)->assertRedirect('/sessions/'.$this->sessionId);

        $this->hold(1);
        $this->scriptPurchase(['agreements' => [self::agreement(0)]]);
        $this->get($path)->assertNotFound();
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3'));
    }

    public function test_signing_later_finishes_a_free_class_with_nothing_signed(): void
    {
        $this->scriptEvent(['agreementsAsked' => true, 'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null)]);
        $this->hold(0);
        $this->scriptPurchase(['agreements' => [self::agreement(0)], 'price' => self::price(0)]);
        $side = $this->side();
        $this->assertInOrder($side, ['Free', 'Sign it now', e(NonmemberSide::SIGN_LATER_WORDS), 'action="http://localhost/sessions/'.$this->sessionId.'/purchases/'.$this->purchaseId.'/completion"', '>'.NonmemberSide::FINISH.'</button>']);
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete', 200, $this->purchase(['state' => 'completed']));

        $this->post($this->path().'/purchases/'.$this->purchaseId.'/completion', ['etag' => '"rTestTag"', 'idempotencyKey' => $this->keyOf($side)])->assertRedirect('http://localhost'.$this->path());

        $this->assertSame(['secret' => self::SECRET], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete')[0]['body']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/agreementSignatures'));
    }

    public function test_a_purchase_that_asks_two_agreements_of_a_buyer_and_a_child_offers_each_of_each_in_turn(): void
    {
        $rules = A::id('laserRules');
        $this->scriptEvent(['etag' => '"rc99ae0cef6342e1c53616a6f39f32777"', 'agreementsAsked' => true, 'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null),
            'documents' => [['id' => $rules, 'etag' => '"rf4454e76f581ab84cabf4335343f00d2"', 'title' => 'Laser safety rules', 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => true, 'linkUrl' => null]]]);
        $this->hold(1);
        $laser = static fn (int $attendee, bool $signed): array => ['documentId' => $rules, 'versionNumber' => 2, 'title' => 'Laser safety rules', 'attendee' => $attendee, 'required' => false, 'signed' => $signed, 'guardianSigns' => false];
        $this->scriptPurchase(['agreements' => [self::agreement(0, true), $laser(0, false), self::agreement(1), $laser(1, false)], 'price' => self::price(0)]);

        $side = $this->side();

        $this->assertInOrder($side, [NonmemberSide::TO_SIGN_MANY_WORDS,
            'Liability waiver, for you', 'data-testid="eventPurchaseAgreementSigned"',
            'Laser safety rules, for you', 'href="/sessions/'.$this->sessionId.'/purchases/'.$this->purchaseId.'/agreements/'.$rules.'/versions/2/attendees/0" data-mh-modal="" data-mh-page="">Sign it now</a>',
            'Liability waiver, for your child', 'href="/sessions/'.$this->sessionId.'/purchases/'.$this->purchaseId.'/agreements/liabilityWaiverxxxxxxx/versions/3/attendees/1" data-mh-modal="" data-mh-page="">Sign it now</a>',
            'Laser safety rules, for your child', 'href="/sessions/'.$this->sessionId.'/purchases/'.$this->purchaseId.'/agreements/'.$rules.'/versions/2/attendees/1" data-mh-modal="" data-mh-page="">Sign it now</a>']);
        $this->assertSame(3, substr_count($side, '>Sign it now</a>'), 'What is signed already offers nothing.');
        $this->assertStringNotContainsString('type="checkbox"', $side, 'An agreement is never a tick.');
    }

    public function test_a_buyer_under_18_is_told_a_parent_or_guardian_signs_each_agreement_by_its_title_and_is_offered_no_signing(): void
    {
        $this->scriptEvent(['agreementsAsked' => true, 'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null)]);
        $this->hold(0);
        $this->scriptPurchase(['agreements' => [self::agreement(0, false, true)], 'price' => self::price(0)]);

        $side = $this->side();

        $this->assertInOrder($side, [e('A parent or guardian signs Liability waiver for you. Bring one when you attend.'), '>'.NonmemberSide::FINISH.'</button>']);
        $this->assertStringNotContainsString('Sign it now', $side);
        $this->assertStringNotContainsString(e(NonmemberSide::SIGN_LATER_WORDS), $side);
    }

    public function test_an_agreement_that_must_be_signed_holds_the_button_back_until_it_is(): void
    {
        $this->scriptEvent(['pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null)]);
        $this->hold(0);
        $this->scriptPurchase(['agreements' => [[...self::agreement(0), 'required' => true]], 'price' => self::price(0)]);

        $side = $this->side();

        $this->assertStringContainsString(NonmemberSide::MUST_SIGN_WORDS, $side);
        $this->assertStringNotContainsString(NonmemberSide::FINISH, $side);
        $this->assertStringNotContainsString(e(NonmemberSide::SIGN_LATER_WORDS), $side);
    }

    public function test_a_refused_finish_is_drawn_on_the_held_step(): void
    {
        $this->scriptEvent(['pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null)]);
        $this->hold(0);
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete', 409, A::refusal('registrationClosed', 'Registration for this session has closed.'));

        $this->post($this->path().'/purchases/'.$this->purchaseId.'/completion', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('c', 32)])->assertStatus(303);
        $this->scriptPurchase(['agreements' => [self::agreement(0)], 'price' => self::price(0)]);

        $this->assertInOrder($this->side(), [NonmemberSide::HELD_TITLE, 'Registration for this session has closed.', NonmemberSide::FINISH]);
    }

    public function test_letting_the_seat_go_cancels_the_purchase_forgets_it_and_draws_the_form_again(): void
    {
        $this->scriptEvent();
        $this->hold(0);
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/cancel', 200, $this->purchase(['state' => 'canceled', 'canceledAt' => A::MOMENT]));

        $this->post($this->path().'/purchases/'.$this->purchaseId.'/cancellation', ['etag' => '"rTestTag"'])->assertRedirect('http://localhost'.$this->path());

        $this->assertSame(['secret' => self::SECRET], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/cancel')[0]['body']);
        $this->assertNull($this->app->make(HeldPurchases::class)->find($this->sessionId));
        $html = (string) $this->get($this->path())->assertOk()->getContent();
        $this->assertStringNotContainsString('data-testid="done"', $html, 'The side drawn again shows the seat let go: nothing more is said.');
        $this->assertStringContainsString('name="email"', self::part($html, 'eventRegisterNonmember'));
    }

    public function test_a_press_for_a_purchase_this_browser_does_not_hold_sends_nothing(): void
    {
        $this->scriptEvent();

        $this->post($this->path().'/purchases/'.$this->purchaseId.'/cancellation')->assertRedirect('http://localhost'.$this->path());
        $this->post($this->path().'/purchases/'.$this->purchaseId.'/completion')->assertRedirect('http://localhost'.$this->path());

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/cancel'));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete'));
    }

    public function test_a_hold_that_ran_out_says_so_above_the_form_and_is_forgotten(): void
    {
        $this->scriptEvent();
        $this->hold(0);
        $this->scriptPurchase(['state' => 'expired', 'expiresAt' => CarbonImmutable::now('UTC')->subMinute()->format('Y-m-d\TH:i:s\Z')]);

        $side = $this->side();

        $this->assertInOrder($side, ['data-testid="eventNonmemberNotice">'.NonmemberSide::RAN_OUT, 'name="email"', NonmemberSide::CONTINUE_PAID]);
        $this->assertNull($this->app->make(HeldPurchases::class)->find($this->sessionId));
    }

    public function test_a_purchase_still_open_past_its_time_is_a_payment_still_going_through_and_checks_again(): void
    {
        $this->scriptEvent();
        $this->hold(0);
        $this->scriptPurchase(['expiresAt' => CarbonImmutable::now('UTC')->subMinute()->format('Y-m-d\TH:i:s\Z'), 'checkoutId' => A::id('checkout')]);

        $side = $this->side();

        $this->assertInOrder($side, ['data-mh-read-again="'.MemberSide::CHECK_AGAIN_SECONDS.'"', 'id="eventNonmember" data-mh-part', MemberSide::PAYING_WORDS, 'href="/sessions/'.$this->sessionId.'"', 'Check again']);
        $this->assertStringNotContainsString('<form', $side);
        $this->assertNotNull($this->app->make(HeldPurchases::class)->find($this->sessionId), 'Kept until it is settled.');
    }

    public function test_a_payment_taken_that_could_not_be_given_says_the_servers_words(): void
    {
        $this->scriptEvent();
        $this->hold(0);
        $this->scriptPurchase(['state' => 'unfulfilled', 'unfulfilledReason' => 'The session was canceled while you paid. Your money is kept for an admin to give back.']);

        $side = $this->side();

        $this->assertStringContainsString('The session was canceled while you paid. Your money is kept for an admin to give back.', $side);
        $this->assertStringNotContainsString('data-testid="eventNonmemberRefund"', $side);
    }

    #[DataProvider('refundStates')]
    public function test_a_payment_taken_that_could_not_be_given_says_where_the_money_is_as_the_server_says(string $state, string $words): void
    {
        $this->scriptEvent();
        $this->hold(0);
        $this->scriptPurchase(['state' => 'unfulfilled', 'unfulfilledReason' => 'The session was canceled while you paid.', 'refund' => RefundStates::refund($state)]);

        $this->assertInOrder($this->side(), ['The session was canceled while you paid.', $words]);
    }

    public function test_a_payment_taken_that_could_not_be_given_without_the_servers_words_no_longer_says_an_admin_will_be_in_touch(): void
    {
        $this->scriptEvent();
        $this->hold(0);
        $this->scriptPurchase(['state' => 'unfulfilled']);

        $side = $this->side();

        $this->assertStringContainsString('You were charged, but your registration could not be created.', $side);
        $this->assertStringNotContainsString('An admin will be in touch', $side);
    }

    public function test_a_purchase_the_server_no_longer_knows_is_forgotten_and_the_form_drawn(): void
    {
        $this->scriptEvent();
        $this->hold(0);
        $this->api->respond('GET', '/api/v1/purchases/'.$this->purchaseId, 404, A::refusal('notFound', 'There is no such purchase.'));

        $this->assertStringContainsString('name="email"', $this->side());
        $this->assertNull($this->app->make(HeldPurchases::class)->find($this->sessionId));
    }

    /**
     * Script readSession's answer to a visitor: a class for everyone, in a week's time, with
     * these fields in place of its own.
     *
     * @param  array<string, mixed>  $fields  Fields of the answer in place of the defaults.
     */
    private function scriptEvent(array $fields = []): void
    {
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->fallback('GET', '/api/v1/sessions/'.$this->sessionId, 200, C::session('event', 'Sample class', $starts, [
            'dateOfBirthAsked' => false, ...$fields,
        ]));
    }

    /**
     * Hold a purchase for the session in this browser's session, as the press keeps it.
     *
     * @param  int  $children  How many children it registers.
     */
    private function hold(int $children): void
    {
        $this->withSession([HeldPurchases::SESSION => [$this->sessionId => ['purchaseId' => $this->purchaseId, 'secret' => self::SECRET, 'children' => $children]]]);
    }

    /**
     * Script readPurchase's answer for the held purchase.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     */
    private function scriptPurchase(array $fields = []): void
    {
        $this->api->fallback('GET', '/api/v1/purchases/'.$this->purchaseId, 200, $this->purchase($fields));
    }

    /**
     * Script the checkout of the held purchase as the press starts it: the purchase read, the payment
     * plugin and the checkout started.
     *
     * @return string The checkout's id.
     */
    private function scriptCheckout(): string
    {
        $checkoutId = A::id('checkout');
        $this->scriptPurchase();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, ['items' => [['id' => A::id('plugin'), 'etag' => '"r65ab542e0a7e53491ed2f307772c2087"', 'name' => 'Sample payments', 'presents' => 'fields', 'savesMethod' => false]]]);
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 201, $this->checkoutStarted($checkoutId));

        return $checkoutId;
    }

    /**
     * What startSessionPurchase answers.
     *
     * @param  array<string, mixed>  $fields  Fields of the purchase in place of the defaults.
     * @return array<string, mixed>
     */
    private function started(array $fields = []): array
    {
        return ['purchase' => $this->purchase($fields), 'secret' => self::SECRET];
    }

    /**
     * What startPurchaseCheckout answers: a checkout of fields for the held purchase.
     *
     * @param  string  $checkoutId  The checkout.
     * @return array<string, mixed>
     */
    private function checkoutStarted(string $checkoutId): array
    {
        $hosts = ['script' => [], 'frame' => [], 'connect' => [], 'image' => [], 'style' => [], 'font' => []];

        return ['checkout' => [
            'id' => $checkoutId,
            'etag' => '"r69ef49f5fd48f076aaabc59e53547b01"', 'state' => 'open', 'purpose' => 'purchase', 'purchaseId' => $this->purchaseId, 'pluginId' => A::id('plugin'),
            'amount' => C::money(3500), 'savesMethod' => false, 'description' => 'Sample class', 'expiresAt' => null, 'failureReason' => null, 'paymentId' => null,
            'presentation' => ['type' => 'fields', 'scripts' => [], 'hosts' => $hosts, 'settings' => ['checkout' => 'sample-co-1', 'saveMethod' => false], 'url' => null, 'nonceAttribute' => null],
        ], 'secret' => 'aCheckoutSecretOfAtLeastOneHundredTwentyEightBits00'];
    }

    /**
     * A purchase as the server answers it: open, one seat held for ten minutes at $35.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function purchase(array $fields = []): array
    {
        return CreditAnswers::purchase([
            'id' => $this->purchaseId,
            'etag' => '"rd7b9f25bef04d2033202ca090968827b"', 'type' => 'registration', 'state' => 'open',
            'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format('Y-m-d\TH:i:s\Z'),
            'subject' => ['type' => 'event', 'id' => $this->sessionId, 'etag' => '"r40096f31be54be21d1a58203629dcc31"', 'name' => 'Sample class'],
            'quantity' => 1, 'price' => self::price(3500), 'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => false, 'checkoutUse' => 'singlePayments',
            'agreements' => [], 'checkoutId' => null, 'made' => [], 'unfulfilledReason' => null, 'refund' => null,
            'createdAt' => A::MOMENT, 'completedAt' => null, 'canceledAt' => null,
            ...$fields,
        ]);
    }

    /**
     * A price as the purchase carries it, of one line.
     *
     * @param  int  $total  Its total, in cents.
     * @return array<string, mixed>
     */
    private static function price(int $total): array
    {
        $money = C::money($total);
        $lines = $total === 0 ? [] : [['type' => 'classSeat', 'forId' => A::id('event'), 'words' => 'A seat', 'listPrice' => $money, 'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]];

        return ['lines' => $lines, 'beforeTax' => $money, 'tax' => C::money(0), 'total' => $money];
    }

    /**
     * The liability waiver as a purchase asks it of one attendee.
     *
     * @param  int  $attendee  Who signs it.
     * @param  bool  $signed  Whether it is signed.
     * @param  bool  $guardianSigns  Whether a parent or guardian signs it for the attendee.
     * @return array<string, mixed>
     */
    private static function agreement(int $attendee, bool $signed = false, bool $guardianSigns = false): array
    {
        return ['documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'title' => 'Liability waiver', 'attendee' => $attendee, 'required' => false, 'signed' => $signed, 'guardianSigns' => $guardianSigns];
    }

    /**
     * The agreement's version as readAgreementVersion answers it.
     *
     * @return array<string, mixed>
     */
    private static function version(): array
    {
        return A::agreementVersion('liabilityWaiver', 3, "I take part at my own risk.\n\nI follow the rules of the shop.");
    }

    /**
     * The nonmember's side as the session's page draws it.
     */
    private function side(): string
    {
        return self::part((string) $this->get($this->path())->assertOk()->getContent(), 'eventRegisterNonmember');
    }

    /**
     * The idempotency key a part's form carries.
     *
     * @param  string  $html  The part.
     */
    private function keyOf(string $html): string
    {
        if (preg_match('#name="idempotencyKey" value="([0-9a-f]{32})"#', $html, $key) !== 1) {
            $this->fail('The form carries an idempotency key.');
        }

        return $key[1];
    }

    /**
     * The session's page's path.
     */
    private function path(): string
    {
        return '/sessions/'.$this->sessionId;
    }

    /**
     * Assert that the parts are in the page in this order.
     *
     * @param  string  $html  The page or a part of it.
     * @param  list<string>  $parts  The parts, in order.
     */
    private function assertInOrder(string $html, array $parts): void
    {
        $at = 0;
        foreach ($parts as $part) {
            $found = strpos($html, $part, $at);
            $this->assertNotFalse($found, 'In order: '.$part);
            $at = $found + strlen($part);
        }
    }

    /**
     * The element whose id or test id is given, as the page draws it.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The element's id.
     */
    private static function part(string $html, string $id): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $element = $document->getElementById($id) ?? $document->querySelector('[data-testid="'.$id.'"]');
        self::assertNotNull($element, 'The page draws '.$id.'.');

        return $document->saveHtml($element);
    }

    /**
     * Each place the server says the money is, with the sentence drawn for it.
     *
     * @return array<string, array{string, string}>
     */
    public static function refundStates(): array
    {
        return RefundStates::states();
    }
}
