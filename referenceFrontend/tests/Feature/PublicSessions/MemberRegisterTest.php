<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessions;

use App\ApiClient\PaymentsSavedMethod;
use App\Http\Controllers\Portal\Registrations\Cancellations;
use App\Http\Controllers\Public\Sessions\ChargeOutcome;
use App\Http\Controllers\Public\Sessions\HeldPurchases;
use App\Http\Controllers\Public\Sessions\MemberSide;
use App\Http\Controllers\Public\Sessions\MemberSides;
use App\Http\Controllers\Public\Sessions\RegisterForSession;
use App\Http\Middleware\RespondToModal;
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

/**
 * The member's side of a session's panel, drawn from what the server answers as the third sketch has it: each state for
 * a member signed in, registering, which signs nothing, with children along and a form sent twice registering once,
 * canceling with what is given back said before the press and the amount the server gave back said after, and another
 * card, which holds the seat and goes to the checkout page (EVT-3, EVT-7, EVT-12, AGE-6).
 */
final class MemberRegisterTest extends PortalTestCase
{
    /** A purchase's secret, as the server shows it once. */
    private const string PURCHASE_SECRET = 'aMembersPurchaseSecretOfAtLeastOneHundredTwentyEight';

    /** The session's id. */
    private string $sessionId;

    /** The registration's id. */
    private string $registrationId;

    public function test_a_free_class_offers_register_alone_with_the_closing_line_and_asks_no_card_and_no_quote(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(4000), null)]);

        $side = $this->side();

        $this->assertInOrder($side, ['<h2 class="mh-register__title" id="eventYoursTitle">Register</h2>', 'As Sample Member', 'Free', 'member price',
            'action="http://localhost/sessions/'.$this->sessionId.'/registrations"', 'name="idempotencyKey" value="', '>Register</button>', 'data-testid="eventTerms">Cancel up to a day before.</p>']);
        $this->assertStringNotContainsString('refund', $side, 'A seat that costs nothing says nothing of a refund.');
        $this->assertStringNotContainsString('Card ending', $side);
        $this->assertStringNotContainsString('type="checkbox"', $side);
        $this->assertStringNotContainsString('releasex', $side, 'A session that asks no agreement says nothing of it.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/paymentMethods'));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/quotePrice'));
    }

    public function test_a_priced_class_draws_the_saved_card_as_the_chosen_row_and_the_amount_the_server_quotes_on_the_button(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null),
            'effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelSecondsBefore' => 172800, 'cancellationFeePercent' => 100, 'registrationClosesSecondsBefore' => 0]]);
        $this->scriptCard();
        $this->api->respond('POST', '/api/v1/quotePrice', 200, self::quote('classSeat', 16000));

        $side = $this->side();

        $this->assertInOrder($side, ['Register', '$160.00', 'member price', 'mh-choices--stacked', 'value="saved" checked', 'Visa ending 4242', 'Register and pay $160.00', 'Cancel up to two days before for a full refund.']);
        $this->assertSame(['type' => 'classSeat', 'thingId' => $this->sessionId], $this->api->callsTo('POST', '/api/v1/quotePrice')[0]['body']);
        $this->assertInOrder($side, ['value="saved" checked', 'Visa ending 4242', 'value="another"', 'Another card', 'Register and pay $160.00']);
        $this->assertStringNotContainsString('next page', $side, 'Nothing under the button about another card.');
    }

    public function test_a_discount_that_applied_by_itself_names_the_price_in_place_of_member_price_with_the_line_under_it(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null),
            'effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelSecondsBefore' => 172800, 'cancellationFeePercent' => 100, 'registrationClosesSecondsBefore' => 0]]);
        $this->scriptCard();
        $list = C::money(16000);
        $off = C::money(12800);
        $this->api->respond('POST', '/api/v1/quotePrice', 200, CreditAnswers::off($off, [
            'lines' => [['type' => 'classSeat', 'forId' => $this->sessionId, 'words' => 'A seat', 'listPrice' => $list, 'adjustments' => [['amount' => C::money(-3200), 'reason' => 'Student price']], 'beforeTax' => $off, 'taxes' => [], 'total' => $off]],
            'beforeTax' => $off, 'tax' => C::money(0), 'total' => $off,
        ]));

        $side = $this->side();

        $this->assertInOrder($side, ['Register', '$128.00', 'Student price', 'Student price', 'Register and pay $128.00']);
        $this->assertStringNotContainsString('member price', $side);
    }

    public function test_a_materials_fee_is_quoted_too_and_the_button_carries_both_totals(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(2000), C::money(3500), C::money(1500)),
            'effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 50, 'registrationClosesSecondsBefore' => 0]]);
        $this->scriptCard();
        $seat = C::money(2100);
        $fee = C::money(1500);
        $this->api->respond('POST', '/api/v1/quotePrice', 200, CreditAnswers::off(C::money(3600), [
            'lines' => [
                ['type' => 'classSeat', 'forId' => $this->sessionId, 'words' => 'A seat', 'listPrice' => $seat, 'adjustments' => [], 'beforeTax' => $seat, 'taxes' => [], 'total' => $seat],
                ['type' => 'materialsFee', 'forId' => $this->sessionId, 'words' => 'Materials', 'listPrice' => $fee, 'adjustments' => [], 'beforeTax' => $fee, 'taxes' => [], 'total' => $fee],
            ],
            'beforeTax' => C::money(3600), 'tax' => C::money(0), 'total' => C::money(3600),
        ]));

        $side = $this->side();

        $this->assertStringContainsString('Register and pay $36.00', $side);
        $this->assertStringContainsString('Cancel up to a day before for a full refund. After that, a cancellation fee of 50% applies.', $side);
        $calls = $this->api->callsTo('POST', '/api/v1/quotePrice');
        $this->assertCount(1, $calls, 'The seat and the fee are priced together, as one invoice holds them.');
        $this->assertSame([['type' => 'classSeat', 'thingId' => $this->sessionId], ['type' => 'materialsFee', 'thingId' => $this->sessionId]], $calls[0]['body']['items'] ?? null);
    }

    public function test_where_the_server_names_one_agreement_to_sign_the_panel_offers_it_by_its_title_now_or_later_and_the_button_registers_all_the_same(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['agreementsAsked' => true, 'yours' => self::yours(true, toSign: ['liabc48a', 3])]);

        $side = $this->side();

        $this->assertInOrder($side, ['data-testid="eventRegisterForm"', 'You have not signed Liability waiver yet.', 'href="/portal/agreements/liabc48a/versions/3?session='.$this->sessionId.'" data-mh-modal="" data-mh-target="eventYours">Sign it now</a>', e(MemberSide::SIGN_LATER_WORDS), '>Register</button>']);
        $this->assertStringNotContainsString('type="checkbox"', $side, 'No tick anywhere.');
        $this->assertStringNotContainsString('name="agreement', $side, 'The form sends nothing of the agreement.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/agreements'), 'The agreement is the one the server names, and no list is searched for it.');
    }

    public function test_with_two_left_to_sign_the_panel_lists_each_by_the_servers_title_with_sign_it_coming_back_to_the_event(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['etag' => '"ra1fbfc1343d0d116306c64eb7fd36e66"', 'agreementsAsked' => true, 'documents' => [self::document('laserRules', 'Laser safety rules', true)],
            'yours' => ['toSign' => [['etag' => '"r4d117d487100793a497da39241e6763c"', 'documentId' => 'liabc48a', 'versionNumber' => 3, 'title' => 'Shop liability waiver'], ['etag' => '"r1769ad04025ecee113b50fbd56ce54b4"', 'documentId' => A::id('laserRules'), 'versionNumber' => 2, 'title' => 'Laser safety rules']]] + self::yours(true)]);

        $side = $this->side();

        $this->assertInOrder($side, ['data-testid="eventRegisterForm"', MemberSide::TO_SIGN_MANY_WORDS,
            'Shop liability waiver', 'href="/portal/agreements/liabc48a/versions/3?session='.$this->sessionId.'" data-mh-modal="" data-mh-target="eventYours eventDocumentsPart">Sign it',
            'Laser safety rules', 'href="/portal/agreements/'.A::id('laserRules').'/versions/2?session='.$this->sessionId.'" data-mh-modal="" data-mh-target="eventYours eventDocumentsPart">Sign it',
            e(MemberSide::SIGN_MANY_LATER_WORDS), '>Register</button>']);
        $this->assertSame(2, substr_count($side, 'data-testid="eventToSignItem"'));
        $this->assertStringNotContainsString('type="checkbox"', $side, 'No tick anywhere.');
    }

    public function test_one_agreement_of_the_program_alone_left_to_sign_is_offered_by_its_title(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['etag' => '"ra1fbfc1343d0d116306c64eb7fd36e66"', 'agreementsAsked' => true, 'documents' => [self::document('laserRules', 'Laser safety rules', true)],
            'yours' => ['toSign' => [['etag' => '"r590f3441267e931b8623a49c6413c4f5"', 'documentId' => A::id('laserRules'), 'versionNumber' => 2, 'title' => 'Laser safety rules']]] + self::yours(true)]);

        $side = $this->side();

        $this->assertInOrder($side, ['data-testid="eventToSignOne"', 'You have not signed Laser safety rules yet.', 'href="/portal/agreements/'.A::id('laserRules').'/versions/2?session='.$this->sessionId.'" data-mh-modal="" data-mh-target="eventYours">Sign it now</a>']);
        $this->assertStringNotContainsString('eventToSignItem', $side);
        $this->assertStringNotContainsString('liability waiver', $side, 'The agreement is not named where it is signed already.');
    }

    public function test_a_class_page_lists_its_programs_documents_and_marks_only_what_is_still_the_members_to_sign(): void
    {
        $this->signInAsMember();
        $documents = [self::document('handout', 'Laser handout', false), self::document('laserRules', 'Laser safety rules', true), self::document('shopRules', 'Shop rules', true)];
        $left = ['toSign' => [['etag' => '"r1b2fba128a61b478592fb42b5504de72"', 'documentId' => A::id('shopRules'), 'versionNumber' => 1, 'title' => 'Shop rules']]] + self::yours(false, registered: 'confirmed');
        $this->scriptEvent(['description' => 'Learn the laser.', 'documents' => $documents, 'yours' => $left]);

        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();
        $listed = self::part($page, 'eventDocuments');
        $still = self::part($page, 'eventStillToSign');

        $this->assertInOrder($page, ['data-testid="eventFacts"', 'Learn the laser.', 'data-testid="eventDocuments"']);
        $sign = 'href="/portal/agreements/'.A::id('shopRules').'/versions/1?session='.$this->sessionId.'" data-mh-modal="" data-mh-target="eventYours eventDocumentsPart"';
        $this->assertInOrder($listed, ['Documents', '>Laser handout</a>', '>Laser safety rules</a>', '>Shop rules</a>', $sign.' data-testid="eventDocumentsSign">Sign it before the class']);
        $this->assertSame(1, substr_count($listed, 'data-testid="eventDocumentsSign"'), 'The one they signed is not marked; only the one still theirs is.');
        $this->assertInOrder($still, ['Still to sign:', 'Shop rules', $sign.'>Sign it']);
        $this->assertSame(1, substr_count($still, 'data-testid="eventStillToSignItem"'));
    }

    public function test_with_everything_signed_a_class_page_marks_nothing_and_draws_no_line_of_what_is_left(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['documents' => [self::document('laserRules', 'Laser safety rules', true), self::document('shopRules', 'Shop rules', true)], 'yours' => self::yours(false, registered: 'confirmed')]);

        $signed = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="eventDocuments"', $signed);
        $this->assertStringNotContainsString('eventDocumentsSign', $signed, 'With both signed, nothing is marked.');
        $this->assertStringNotContainsString('eventStillToSign', $signed, 'With nothing left, no line.');
    }

    public function test_a_class_page_names_what_is_still_to_sign_by_the_servers_title_where_its_documents_do_not_list_it(): void
    {
        $this->signInAsMember();
        $left = ['toSign' => [['etag' => '"r1a6999d20404e659e53b5c3946b018d9"', 'documentId' => 'liabc48a', 'versionNumber' => 3, 'title' => 'Shop liability waiver']]] + self::yours(false, registered: 'confirmed');
        $this->scriptEvent(['etag' => '"ra1fbfc1343d0d116306c64eb7fd36e66"', 'agreementsAsked' => true, 'documents' => [self::document('laserRules', 'Laser safety rules', true)], 'yours' => $left]);

        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();

        $this->assertInOrder(self::part($page, 'eventStillToSign'), ['Still to sign:', 'Shop liability waiver', 'href="/portal/agreements/liabc48a/versions/3?session='.$this->sessionId.'"']);
        $this->assertStringNotContainsString('eventDocumentsSign', self::part($page, 'eventDocuments'), 'A document the program does not list is not marked among its documents.');
    }

    public function test_once_the_server_says_the_class_has_started_a_document_still_to_sign_says_sign_it_whatever_the_frontends_clock(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['started' => true, 'documents' => [self::document('laserRules', 'Laser safety rules', true)],
            'yours' => ['toSign' => [['etag' => '"r2bddc098394c6ec35345917158c8acd5"', 'documentId' => A::id('laserRules'), 'versionNumber' => 2, 'title' => 'Laser safety rules']]] + self::yours(false, registered: 'confirmed')]);
        $this->travelTo(CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(13, 0));

        $listed = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventDocuments');

        $this->assertStringContainsString('data-testid="eventDocumentsSign">Sign it<span class="visually-hidden"> Laser safety rules</span></a>', $listed);
        $this->assertStringNotContainsString('before the class', $listed);
    }

    public function test_until_the_server_says_the_class_has_started_a_document_still_to_sign_says_before_the_class_whatever_the_frontends_clock(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['started' => false, 'documents' => [self::document('laserRules', 'Laser safety rules', true)],
            'yours' => ['toSign' => [['etag' => '"rbd474ab08a1abdc4ed2b2ad87e91ba09"', 'documentId' => A::id('laserRules'), 'versionNumber' => 2, 'title' => 'Laser safety rules']]] + self::yours(false, registered: 'confirmed')]);
        $this->travelTo(CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(15, 0));

        $listed = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventDocuments');

        $this->assertStringContainsString('data-testid="eventDocumentsSign">Sign it before the class<span class="visually-hidden"> Laser safety rules</span></a>', $listed);
    }

    public function test_a_class_page_lists_the_classs_links_after_its_programs_documents_each_opening_in_a_new_tab(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['etag' => '"r947e014aa1fc2b1c99fb02a738fb8817"', 'documents' => [self::document('handout', 'Laser handout', false)], 'programLinks' => [['title' => 'Laser primer', 'url' => 'https://wiki.example.org/laser', 'description' => '']], 'links' => [['title' => 'Laser slides', 'url' => 'https://slides.example.org/laser', 'description' => '']],
            'yours' => self::yours(false, registered: 'confirmed')]);

        $listed = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventDocuments');

        $this->assertMatchesRegularExpression('#Documents.*>Laser handout</a>.*data-testid="eventDocumentsProgramLink">Laser primer</a>.*<li data-testid="eventDocumentsItem"><a href="https://slides\.example\.org/laser" target="_blank" rel="noopener noreferrer" data-testid="eventDocumentsClassLink">Laser slides</a> <span class="text-secondary small" data-testid="externalLinkHost">slides\.example\.org, opens in a new tab</span></li>#s', $listed);
    }

    public function test_a_class_page_whose_links_the_server_does_not_give_draws_none_and_with_no_document_no_heading(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['documents' => []]);

        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();

        $this->assertStringNotContainsString('ClassLink', $page);
        $this->assertStringNotContainsString('data-testid="eventDocuments"', $page);
    }

    public function test_a_class_whose_program_carries_no_document_draws_no_documents(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['documents' => []]);

        $this->get($this->sessionPage($this->path()))->assertOk()->assertDontSee('data-testid="eventDocuments"', false);
    }

    public function test_where_the_server_names_nothing_to_sign_the_panel_offers_nothing_to_sign(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['agreementsAsked' => true]);

        $side = $this->side();

        $this->assertStringNotContainsString('releasex', $side);
        $this->assertStringContainsString('>Register</button>', $side);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/agreements'), 'Nobody is asked which agreement, where none is to sign.');
    }

    public function test_with_something_to_pay_and_no_saved_card_the_side_offers_another_card_alone(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null)]);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/paymentMethods', 200, A::list([]));
        $this->api->respond('POST', '/api/v1/quotePrice', 200, self::quote('classSeat', 16000));

        $side = $this->side();

        $this->assertInOrder($side, ['value="another" checked', 'Another card', 'Register and pay $160.00']);
        $this->assertStringNotContainsString('value="saved"', $side);
    }

    public function test_another_card_holds_the_seat_at_the_members_price_and_goes_to_the_checkout_which_comes_back_to_the_event(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null)]);
        $purchaseId = A::id('purchase');
        $checkoutId = A::id('checkout');
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => self::purchase($purchaseId, $this->sessionId), 'secret' => self::PURCHASE_SECRET]);
        $this->api->respond('GET', '/api/v1/purchases/'.$purchaseId, 200, self::purchase($purchaseId, $this->sessionId));
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, ['items' => [['id' => A::id('plugin'), 'etag' => '"rf7d63ea20eca98c0906b0fab486a43b8"', 'name' => 'Sample payments', 'presents' => 'fields', 'savesMethod' => false]], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->respond('POST', '/api/v1/purchases/'.$purchaseId.'/checkouts', 201, self::checkoutStarted($checkoutId, $purchaseId));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('e', 32), 'method' => 'another'])->assertStatus(303)->assertRedirect('/checkout/'.$checkoutId);

        $start = $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases')[0];
        $this->assertSame([], $start['body'], 'The member comes alone, and nothing typed is sent: they are on record.');
        $this->assertSame(str_repeat('e', 32), $start['headers']['Idempotency-Key'] ?? null);
        $this->assertSame(['secret' => self::PURCHASE_SECRET, 'pluginId' => A::id('plugin'), 'expectedTotal' => ['amount' => 16000, 'currency' => 'USD']], CheckoutWayBack::without($this->api->callsTo('POST', '/api/v1/purchases/'.$purchaseId.'/checkouts')[0]['body']), 'The checkout is for the total the start answered.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations'), 'The saved card is not charged.');
        $kept = $this->app->make(Session::class)->get(CheckoutSessions::SESSION)[$checkoutId] ?? [];
        $this->assertSame('/sessions/'.$this->sessionId, $kept['backTo'] ?? null, 'The checkout page comes back to the session.');
    }

    public function test_another_card_for_a_seat_the_members_credit_covers_completes_it_with_no_checkout(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null)]);
        $purchaseId = A::id('purchase');
        $covered = ['creditApplied' => C::money(16000), 'amountDue' => C::money(0)];
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => self::purchase($purchaseId, $this->sessionId, $covered), 'secret' => self::PURCHASE_SECRET]);
        $this->api->respond('POST', '/api/v1/purchases/'.$purchaseId.'/complete', 200, self::purchase($purchaseId, $this->sessionId, ['state' => 'completed', ...$covered]));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('e', 32), 'method' => 'another'])->assertStatus(303)->assertRedirect($this->path());

        $this->assertSame(['secret' => self::PURCHASE_SECRET], $this->api->callsTo('POST', '/api/v1/purchases/'.$purchaseId.'/complete')[0]['body']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$purchaseId.'/checkouts'), 'No checkout is started.');
    }

    public function test_a_seat_this_browser_holds_whose_payment_is_going_through_says_so_and_offers_no_button(): void
    {
        $this->signInAsMember();
        $purchaseId = A::id('purchase');
        $this->withSession([HeldPurchases::SESSION => [A::id('event') => ['purchaseId' => $purchaseId, 'secret' => self::PURCHASE_SECRET, 'children' => 0]]]);
        $this->scriptEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null)]);
        $this->api->respond('GET', '/api/v1/purchases/'.$purchaseId, 200, self::purchase($purchaseId, $this->sessionId, ['paymentUnderWay' => true]));

        $side = $this->side();

        $this->assertStringContainsString(MemberSide::UNDER_WAY_WORDS, $side);
        $this->assertStringNotContainsString('<button', $side);
        $this->assertNotNull($this->app->make(HeldPurchases::class)->find($this->sessionId), 'The purchase is kept.');
    }

    #[DataProvider('refundStates')]
    public function test_a_seat_this_browser_paid_for_that_could_not_be_given_says_where_the_money_is_as_the_server_says(string $state, string $words): void
    {
        $side = $this->unfulfilledSide(['unfulfilledReason' => 'The class was canceled while you paid.', 'refund' => RefundStates::refund($state)]);

        $this->assertInOrder($side, ['The class was canceled while you paid. '.$words]);
        $this->assertStringNotContainsString('An admin will be in touch', $side);
    }

    public function test_a_seat_this_browser_paid_for_that_could_not_be_given_with_no_refund_answered_says_the_reason_alone(): void
    {
        $side = $this->unfulfilledSide(['unfulfilledReason' => 'The class was canceled while you paid.']);

        $this->assertStringContainsString('The class was canceled while you paid.', $side);
        $this->assertStringNotContainsString('Your payment of', $side);
    }

    public function test_where_the_server_says_a_payment_for_a_seat_here_is_going_through_the_panel_says_so_and_offers_no_button(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['yours' => [...self::yours(false, 'paymentUnderWay', MemberSide::UNDER_WAY_WORDS), 'paymentUnderWay' => true]]);

        $side = $this->side();

        $this->assertStringContainsString(MemberSide::UNDER_WAY_WORDS, $side);
        $this->assertStringNotContainsString('<button', $side);
    }

    public function test_another_card_opens_a_purchase_for_who_is_ticked_and_never_pays_a_purchase_this_browser_kept(): void
    {
        $this->signInAsMember();
        $kept = A::id('kept');
        $this->withSession([HeldPurchases::SESSION => [A::id('event') => ['purchaseId' => $kept, 'secret' => 'aVisitorsOwnPurchaseSecret', 'children' => 0, 'email' => 'visitor@example.org']]]);
        $this->scriptEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null)]);
        $purchaseId = A::id('purchase');
        $checkoutId = A::id('checkout');
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => self::purchase($purchaseId, $this->sessionId), 'secret' => self::PURCHASE_SECRET]);
        $this->api->respond('GET', '/api/v1/purchases/'.$purchaseId, 200, self::purchase($purchaseId, $this->sessionId));
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, ['items' => [['id' => A::id('plugin'), 'etag' => '"rf7d63ea20eca98c0906b0fab486a43b8"', 'name' => 'Sample payments', 'presents' => 'fields', 'savesMethod' => false]], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->respond('POST', '/api/v1/purchases/'.$purchaseId.'/checkouts', 201, self::checkoutStarted($checkoutId, $purchaseId));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('e', 32), 'method' => 'another'])->assertStatus(303)->assertRedirect('/checkout/'.$checkoutId);

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases'), 'A purchase is opened for the member.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$kept.'/checkouts'), 'The purchase kept is never paid.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/purchases/'.$kept));
    }

    public function test_a_refusal_that_a_payment_is_going_through_is_drawn_and_forgets_nothing(): void
    {
        $this->signInAsMember();
        $kept = A::id('kept');
        $this->withSession([HeldPurchases::SESSION => [A::id('event') => ['purchaseId' => $kept, 'secret' => self::PURCHASE_SECRET, 'children' => 0]]]);
        $this->scriptEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null)]);
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 409, A::refusal('paymentUnderWay', MemberSide::UNDER_WAY_WORDS));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('e', 32), 'method' => 'another'])->assertStatus(303);

        $this->assertSame($kept, $this->app->make(HeldPurchases::class)->find($this->sessionId)['purchaseId'] ?? null, 'What was kept is kept.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$kept.'/checkouts'));
    }

    public function test_back_from_the_checkout_a_payment_still_going_through_waits_and_once_paid_says_registered(): void
    {
        $this->signInAsMember();
        $purchaseId = A::id('purchase');
        $this->withSession([HeldPurchases::SESSION => [A::id('event') => ['purchaseId' => $purchaseId, 'secret' => self::PURCHASE_SECRET, 'children' => 0]]]);
        $this->scriptEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null)]);
        $this->scriptEvent(['yours' => self::yours(false, registered: 'confirmed')]);
        $this->api->respond('GET', '/api/v1/purchases/'.$purchaseId, 200, self::purchase($purchaseId, $this->sessionId, ['expiresAt' => CarbonImmutable::now('UTC')->subMinute()->format('Y-m-d\TH:i:s\Z')]))
            ->respond('GET', '/api/v1/purchases/'.$purchaseId, 200, self::purchase($purchaseId, $this->sessionId, ['state' => 'completed']));

        $waiting = $this->side();
        $this->assertInOrder($waiting, ['data-mh-read-again="'.MemberSide::CHECK_AGAIN_SECONDS.'"', 'id="eventYours" data-mh-part', ChargeOutcome::WAITING, 'Check again']);

        $side = $this->side();
        $this->assertStringContainsString('<h2 class="mh-register__title" id="eventYoursTitle">Your registration</h2>', $side);
        $this->assertStringNotContainsString('You are registered', $side, 'Once paid, the panel\'s mark says it, and the side does not.');
        $this->assertNotNull($this->app->make(HeldPurchases::class)->find($this->sessionId)['settledAt'] ?? null, 'Kept for a while once paid, from its first draw as paid.');
    }

    /**
     * The member's side of the session where this browser holds a purchase that ended unfulfilled.
     *
     * @param  array<string, mixed>  $fields  Fields of the purchase in place of the defaults.
     */
    private function unfulfilledSide(array $fields): string
    {
        $this->signInAsMember();
        $purchaseId = A::id('purchase');
        $this->withSession([HeldPurchases::SESSION => [A::id('event') => ['purchaseId' => $purchaseId, 'secret' => self::PURCHASE_SECRET, 'children' => 0]]]);
        $this->scriptEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null)]);
        $this->api->respond('GET', '/api/v1/purchases/'.$purchaseId, 200, self::purchase($purchaseId, $this->sessionId, ['state' => 'unfulfilled', ...$fields]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/paymentMethods', 200, A::list([]));
        $this->api->respond('POST', '/api/v1/quotePrice', 200, self::quote('classSeat', 16000));

        return $this->side();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function missing(): array
    {
        return [
            'full' => ['sessionFull', 'This session is full.'],
            'closed' => ['registrationClosed', 'Registration for this session has closed.'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refused(): array
    {
        return [
            'age' => ['ageLineExcludes', 'This session is not open to people of your age on the day it starts.'],
            'guardian' => ['guardianNeeded', 'At your age this session is attended with a guardian. Your guardian registers you together with themselves.'],
            'members only' => ['audienceExcludes', 'This session is for members in good standing, and you are not one now. A membership in good standing opens it.'],
        ];
    }

    #[DataProvider('refused')]
    public function test_an_age_or_members_only_refusal_draws_register_disabled_with_the_servers_words_under_it(string $code, string $words): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['yours' => self::yours(false, $code, $words)]);

        $side = $this->side();

        $this->assertInOrder($side, ['<button type="button" class="btn btn-primary w-100" disabled="" data-testid="eventRegisterButton">Register</button>', '<p class="mh-register__after" data-testid="eventMissing">'.e($words).'</p>']);
        $this->assertStringNotContainsString('<form', $side);
    }

    #[DataProvider('missing')]
    public function test_what_the_server_says_is_missing_stands_in_place_of_the_button_in_its_own_words(string $code, string $words): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['yours' => self::yours(false, $code, $words)]);

        $side = $this->side();

        $this->assertStringContainsString('<p class="mb-0" data-testid="eventMissing">'.e($words).'</p>', $side);
        $this->assertStringNotContainsString('<button', $side);
        $this->assertStringNotContainsString('<form', $side);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function pages(): array
    {
        return ['the session\'s page' => [false], 'the calendar\'s panel' => [true]];
    }

    #[DataProvider('pages')]
    public function test_a_block_from_registering_draws_register_disabled_with_the_servers_words_under_it(bool $calendar): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['yours' => self::yours(false, 'registrationBlocked', "You can't register for classes until Friday, December 18.")]);

        $side = self::part((string) $this->get($this->sessionPage($this->path()), $calendar ? [RespondToModal::HEADER => '1'] : [])->assertOk()->getContent(), 'eventRegisterMember');

        $this->assertInOrder($side, ['<button type="button" class="btn btn-primary w-100" disabled="" data-testid="eventRegisterButton">Register</button>', '<p class="mh-register__after" data-testid="eventBlocked">You can\'t register for classes until Friday, December 18.</p>']);
        $this->assertStringNotContainsString('<form', $side);
        $this->assertStringNotContainsString('data-testid="eventMissing"', $side);
    }

    public function test_a_press_refused_for_a_block_says_the_servers_words_at_the_top_of_the_side_once(): void
    {
        $this->signInAsMember();
        $this->sessionId = A::id('event');
        $words = "You can't register for classes until Friday, December 18.";
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 422, A::refusal('registrationBlocked', $words));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('02', 16)])->assertStatus(303);

        $this->scriptEvent(['yours' => self::yours(false, 'registrationBlocked', $words)]);
        $side = $this->side();
        $this->assertInOrder($side, ['data-testid="eventRefused"', $words, 'disabled="" data-testid="eventRegisterButton"']);
        $this->assertSame(1, substr_count($side, $words), 'Said once, at the top.');
    }

    public function test_registered_the_panel_says_so_with_when_and_where_and_offers_cancel_behind_a_box_that_says_what_is_given_back(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['etag' => '"rd179f575e9f51f6048f133b37c608865"', 'priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null),
            'yours' => self::yours(false, registered: 'confirmed'),
            'effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelSecondsBefore' => 172800, 'cancellationFeePercent' => 100, 'fullRefundUntil' => CarbonImmutable::now('UTC')->addDays(5)->format('Y-m-d\TH:i:s\Z'), 'registrationClosesSecondsBefore' => 0]]);

        $html = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();
        $side = self::part($html, 'eventRegisterMember');

        $this->assertStringContainsString('data-testid="eventYoursMark">You are registered</span>', self::part($html, 'eventPanel'), 'The mark says it, as the kit\'s sample panel does.');
        $this->assertSame(1, substr_count(self::part($html, 'eventPanel'), 'You are registered'), 'The panel says it once, in its mark.');
        $this->assertInOrder($side, ['<h2 class="mh-register__title" id="eventYoursTitle">Your registration</h2>', 'data-testid="eventRegisteredWhen"', 'Area one',
            '<summary class="btn btn-outline-danger">Cancel my registration</summary>', 'Cancel your registration?',
            'action="http://localhost/sessions/'.$this->sessionId.'/registrations/'.$this->registrationId.'/cancellation"', 'name="idempotencyKey"',
            'Your seat is released, and everything you paid is refunded to the payment method you used. What cannot go back that way is added to your credit.', 'Keep my registration', 'Cancel my registration</button>']);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/paymentMethods'));
    }

    public function test_registered_the_panel_says_what_the_registration_rests_on_and_its_cancel_warns_and_cancels_both(): void
    {
        $this->signInAsMember();
        $earlierEnds = CarbonImmutable::now('UTC')->addDays(3);
        $laterStarts = CarbonImmutable::now('UTC')->addDays(14);
        $this->scriptEvent(['yours' => [...self::yours(false, registered: 'confirmed'), 'registration' => C::yoursRegistration(A::id('registration'),
            restsOn: [['certification' => ['id' => A::id('woodShopSafety'), 'etag' => '"r0877ef60acc003bde9ba468885d471ef"', 'name' => 'Wood Shop Safety'], 'registration' => ['id' => A::id('earlier'), 'etag' => '"rdd6ab0988ab034cb41f3ac3b9732d062"', 'session' => ['id' => A::id('earlierEvent'), 'etag' => '"rf96e32984eb997c6dc8ceef896ffe91d"', 'name' => 'Intro to the Wood Shop'], 'endsOn' => $earlierEnds->format('Y-m-d')]]],
            linked: [['id' => A::id('router'), 'etag' => '"rea4b8720111af8c3eb4a7fa38010b9f6"', 'session' => ['id' => A::id('routerEvent'), 'etag' => '"r5558c4cc02528eba8bdf9f7e0aefd260"', 'name' => 'Router Table'], 'startsOn' => $laterStarts->format('Y-m-d'), 'link' => 'restsOnThis']])]]);

        $side = $this->side();

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/registrations/'.$this->registrationId), 'No registration is read by itself.');
        $this->assertInOrder($side, [
            'data-testid="restsOn">Needs Wood Shop Safety. Your seat in Intro to the Wood Shop on '.$earlierEnds->format('l, F j').' gives it.</p>',
            'data-testid="dependsOnThis">Your registration for Router Table on '.$laterStarts->format('l, F j').' depends on this one.</p>',
            'Cancel my registration</summary>', 'name="cancelLinked" value="1"',
            'Canceling this one also cancels your registration for Router Table on '.$laterStarts->format('l, F j').'.', 'Cancel both</button>',
        ]);
    }

    public function test_after_the_full_refund_ends_the_box_says_the_share_given_back(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['etag' => '"rd179f575e9f51f6048f133b37c608865"', 'priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null),
            'yours' => self::yours(false, registered: 'confirmed', fullRefundUntil: CarbonImmutable::now('UTC')->subHour()->format('Y-m-d\TH:i:s\Z')),
            'effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 75, 'fullRefundUntil' => CarbonImmutable::now('UTC')->subHour()->format('Y-m-d\TH:i:s\Z'), 'registrationClosesSecondsBefore' => 0]]);

        $this->assertStringContainsString('Your seat is released, and what you paid is refunded less a cancellation fee of 75%, to the payment method you used. What cannot go back that way is added to your credit.', $this->side());
    }

    public function test_a_registration_the_server_gives_a_full_refund_until_the_start_says_so_though_the_events_deadline_has_passed(): void
    {
        $this->signInAsMember();
        $this->sessionId = A::id('event');
        $starts = CarbonImmutable::now('UTC')->addHours(5)->startOfMinute();
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 200, C::session('event', 'Sample class', $starts->toDateTimeImmutable(), [
            'etag' => '"rd179f575e9f51f6048f133b37c608865"',
            'priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null),
            'yours' => self::yours(false, registered: 'confirmed', fullRefundUntil: $starts->format('Y-m-d\TH:i:s\Z')),
            'effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 75, 'fullRefundUntil' => $starts->subHours(24)->format('Y-m-d\TH:i:s\Z'), 'registrationClosesSecondsBefore' => 0],
        ]));

        $side = $this->side();

        $this->assertStringContainsString('Your seat is released, and everything you paid is refunded to the payment method you used. What cannot go back that way is added to your credit.', $side);
        $this->assertStringContainsString('Cancel any time before it starts for a full refund.', $side);
    }

    public function test_after_the_full_refund_ends_with_nothing_given_back_the_cancel_stays_and_the_box_says_nothing_is_given_back(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['etag' => '"rd179f575e9f51f6048f133b37c608865"', 'priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null),
            'yours' => self::yours(false, registered: 'confirmed', fullRefundUntil: CarbonImmutable::now('UTC')->subHour()->format('Y-m-d\TH:i:s\Z')),
            'effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 100, 'fullRefundUntil' => CarbonImmutable::now('UTC')->subHour()->format('Y-m-d\TH:i:s\Z'), 'registrationClosesSecondsBefore' => 0]]);

        $side = $this->side();

        $this->assertInOrder($side, ['Cancel my registration</summary>', 'It is too close to the start for anything to be refunded.', 'Cancel my registration</button>']);
        $this->assertStringNotContainsString('eventTooLate', $side);
    }

    public function test_where_the_server_says_the_person_may_cancel_no_more_the_panel_says_it_is_too_late_and_offers_no_cancel(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['etag' => '"rd179f575e9f51f6048f133b37c608865"', 'priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null),
            'yours' => self::yours(false, registered: 'confirmed', mayCancel: false),
            'effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 50, 'fullRefundUntil' => CarbonImmutable::now('UTC')->addDays(5)->format('Y-m-d\TH:i:s\Z'), 'registrationClosesSecondsBefore' => 0]]);

        $side = $this->side();

        $this->assertStringContainsString('<h2 class="mh-register__title" id="eventYoursTitle">Your registration</h2>', $side);
        $this->assertStringContainsString('data-testid="eventTooLate">'.MemberSide::TOO_LATE_WORDS.'</p>', $side);
        $this->assertStringNotContainsString('Cancel my registration', $side, 'No cancel is drawn, though the times alone would allow one: the server decides.');
        $this->assertStringNotContainsString('/cancellation', $side);
        $this->assertStringNotContainsString('given back', $side);
    }

    public function test_a_free_seat_that_may_be_canceled_no_more_keeps_its_words_and_says_nothing_of_a_refund(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['etag' => '"rd179f575e9f51f6048f133b37c608865"', 'priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(4000), null),
            'yours' => self::yours(false, registered: 'confirmed', mayCancel: false),
            'effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 100, 'fullRefundUntil' => CarbonImmutable::now('UTC')->addDays(5)->format('Y-m-d\TH:i:s\Z'), 'registrationClosesSecondsBefore' => 0]]);

        $side = $this->side();

        $this->assertStringContainsString('data-testid="eventTooLate">'.MemberSide::TOO_LATE_WORDS.'</p>', $side);
        $this->assertStringNotContainsString('refund', $side);
    }

    public function test_a_registration_whose_payment_is_going_through_says_so_and_offers_no_cancel(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['yours' => self::yours(false, registered: 'awaitingPayment')]);

        $html = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();
        $side = self::part($html, 'eventRegisterMember');

        $this->assertStringContainsString('<h2 class="mh-register__title" id="eventYoursTitle">'.MemberSide::PAYING_TITLE.'</h2>', $side);
        $this->assertStringContainsString(MemberSide::PAYING_WORDS, $side);
        $this->assertStringNotContainsString('You are registered', self::part($html, 'eventPanel'), 'Nothing says they are registered before they are.');
        $this->assertStringNotContainsString('eventYoursMark', $html);
        $this->assertStringNotContainsString('Cancel my registration', $side);
        $this->assertStringNotContainsString('<form', $side);
    }

    public function test_a_canceled_or_ended_event_offers_nothing_to_register_with(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['over' => true, 'yours' => self::yours(false, 'sessionEnded', 'This session is over.')]);

        $panel = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventPanel');

        $this->assertStringNotContainsString('eventRegisterMember', $panel);
        $this->assertStringNotContainsString('<form', $panel);
    }

    public function test_where_the_server_says_nothing_of_the_person_the_side_says_it_cannot_be_told_now(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['yours' => null]);

        $side = $this->side();

        $this->assertStringContainsString(MemberSide::UNKNOWN_WORDS, $side);
        $this->assertStringNotContainsString('<button', $side);
    }

    public function test_credit_that_comes_off_is_drawn_under_the_price_and_the_press_is_held_to_what_the_card_is_charged(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null)]);
        $this->scriptCard();
        $quote = self::quote('classSeat', 16000);
        $this->api->respond('POST', '/api/v1/quotePrice', 200, [...$quote, 'creditApplied' => C::money(6000), 'amountDue' => C::money(10000)]);

        $side = $this->side();

        $this->assertInOrder($side, ['data-testid="eventCredit"', 'Credit', '−$60.00', 'data-testid="eventDue"', 'You pay', '$100.00', 'name="'.MemberSide::SHOWN_FIELD.'" value="10000 USD"', 'Register and pay $100.00']);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, self::made('confirmed'));
        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('ab', 16), 'method' => MemberSide::SAVED, MemberSide::SHOWN_FIELD => '10000 USD'])->assertStatus(303);
        $this->assertSame(['sessionId' => $this->sessionId, 'expectedTotal' => ['amount' => 10000, 'currency' => 'USD']], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations')[0]['body'], 'The press is held to what the card is charged.');
    }

    public function test_where_the_event_takes_guests_the_panel_asks_how_many_people_and_sends_them(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['guestLimit' => 2]);

        $side = $this->side();

        $this->assertInOrder($side, ['People you are bringing', '<option value="0" selected', '<option value="1"', '<option value="2"', 'Each takes a seat. We do not need their names.', '>Register</button>']);
        $this->assertStringNotContainsString('<option value="3"', $side);
        $this->assertStringNotContainsString('guest', strtolower(strip_tags($side)), 'The panel never says guest.');
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, self::made('confirmed'));
        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('ab', 16), 'guestCount' => '2'])->assertStatus(303);
        $this->assertSame(['sessionId' => $this->sessionId, 'guestCount' => 2], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations')[0]['body']);
    }

    public function test_where_the_event_takes_no_guests_the_panel_asks_none(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['guestLimit' => 0]);

        $this->assertStringNotContainsString('People you are bringing', $this->side());
    }

    public function test_registering_sends_nothing_of_an_agreement_and_the_confirmation_reminds_once_of_the_agreement_still_to_sign(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, self::made('confirmed'));
        $this->sessionId = A::id('event');

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('ab', 16), 'releasex' => '1', 'agreementVersion' => '3'])
            ->assertStatus(303)->assertRedirect('http://localhost'.$this->path());

        $call = $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations')[0];
        $this->assertSame(['sessionId' => $this->sessionId], $call['body'], 'Registering signs nothing, whatever the form sends.');
        $this->assertSame(str_repeat('ab', 16), $call['headers']['Idempotency-Key']);
        $this->scriptEvent(['agreementsAsked' => true, 'yours' => self::yours(false, registered: 'confirmed', toSign: ['liabc48a', 3])]);
        $this->assertInOrder($this->side(), ['Your registration</h2>', 'data-testid="eventToSignOneReminder"', 'You still need to sign Liability waiver before the class.', 'href="/portal/agreements/liabc48a/versions/3?session='.$this->sessionId.'" data-mh-modal="" data-mh-target="eventYours">Sign it now</a>']);
        $this->assertStringNotContainsString('eventToSignOneReminder', $this->side(), 'The reminder is drawn once, with the confirmation.');
    }

    public function test_the_confirmation_reminds_once_of_each_left_to_sign_where_more_than_one_is(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, self::made('confirmed'));
        $this->sessionId = A::id('event');
        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('cd', 16)])->assertStatus(303);
        $this->scriptEvent(['etag' => '"ra1fbfc1343d0d116306c64eb7fd36e66"', 'agreementsAsked' => true, 'documents' => [self::document('laserRules', 'Laser safety rules', true)],
            'yours' => ['toSign' => [['etag' => '"r1f44636469e28fde8d7d45466d5bd228"', 'documentId' => 'liabc48a', 'versionNumber' => 3, 'title' => 'Shop liability waiver'], ['etag' => '"r99a0553644f6b972f62fa7bf10fb05f2"', 'documentId' => A::id('laserRules'), 'versionNumber' => 2, 'title' => 'Laser safety rules']]] + self::yours(false, registered: 'confirmed')]);

        $this->assertInOrder($this->side(), ['Your registration</h2>', 'data-testid="eventToSignReminder"', MemberSide::REMINDER_MANY_WORDS, 'Shop liability waiver', 'Laser safety rules']);
    }

    public function test_a_charge_still_going_through_is_said_so_once_registered(): void
    {
        $this->signInAsMember();
        $this->sessionId = A::id('event');
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, self::made('awaitingPayment'));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('cd', 16)])->assertStatus(303)
            ->assertSessionHas('admin.done', MemberSide::PAYING_WORDS);
    }

    public function test_a_full_class_refused_at_the_press_is_drawn_on_the_panel_in_the_servers_words(): void
    {
        $this->signInAsMember();
        $this->sessionId = A::id('event');
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 409, A::refusal('sessionFull', 'This session is full.'));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('01', 16)])->assertStatus(303);

        $this->scriptEvent(['yours' => self::yours(false, 'sessionFull', 'This session is full.')]);
        $this->assertStringContainsString('data-testid="eventRefused"', $this->side());
    }

    public function test_a_form_sent_twice_carries_one_key_so_the_server_registers_once(): void
    {
        $this->signInAsMember();
        $this->scriptEvent();
        $key = $this->keyOf($this->side());
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, self::made('confirmed'));

        $this->post($this->path().'/registrations', ['idempotencyKey' => $key])->assertStatus(303);
        $this->post($this->path().'/registrations', ['idempotencyKey' => $key])->assertStatus(303);

        $calls = $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations');
        $this->assertCount(2, $calls);
        $this->assertSame([$key, $key], array_map(static fn (array $call): string => $call['headers']['Idempotency-Key'], $calls), 'Both carry the key the page drew, so the server answers the second with the first and registers once.');
    }

    public function test_the_attendees_are_the_servers_others_adults_first_a_child_under_18_and_one_who_cannot_be_registered_drawn_disabled_with_its_words(): void
    {
        $adult = A::personSummary('adult', 'Sample Partner');
        $blocked = A::personSummary('blocked', 'Blocked Adult');
        $child = A::personSummary('child', 'Sample Child');
        $young = A::personSummary('young', 'Young Child');
        $this->signInAsMember();
        $this->scriptEvent(['yours' => [...self::yours(true), 'others' => [
            C::other($adult), C::other($blocked, mayRegister: false, code: 'registrationBlocked', words: 'They cannot register for classes until December 1.'),
            C::other($child, under18: true), C::other($young, under18: true, mayRegister: false, code: 'guardianNeeded', words: 'This class takes them only with a guardian.'),
        ]]]);

        $side = $this->side();

        $this->assertInOrder($side, ['Attendees', 'name="who[]" value="'.$this->personId.'"', 'checked', 'Me, Sample Member',
            'value="'.$adult['id'].'"', 'Sample Partner',
            'value="'.$blocked['id'].'"', 'disabled', 'Blocked Adult', 'They cannot register for classes until December 1.',
            'value="'.$child['id'].'"', 'Sample Child', MemberSide::UNDER_18,
            'value="'.$young['id'].'"', 'Young Child', MemberSide::WITH_GUARDIAN]);
        $this->assertSame(1, substr_count($side, ' disabled'), 'Only the person the server says cannot be registered is disabled; a child who comes with a guardian keeps the tick.');
        $this->assertStringNotContainsString('This class takes them only with a guardian.', $side);
        $this->assertStringNotContainsString(MemberSide::ADULTS_SIGN, $side, 'The session asks nothing to be signed.');
    }

    public function test_a_member_who_does_not_attend_registers_another_adult_on_their_path_with_the_others_ticked(): void
    {
        $adult = A::personSummary('adult', 'Sample Partner');
        $child = A::personSummary('child', 'Sample Child');
        $this->signInAsMember();
        $this->scriptEvent(['yours' => [...self::yours(true), 'others' => [C::other($adult), C::other($child, under18: true)]]]);
        $this->api->respond('POST', '/api/v1/people/'.$adult['id'].'/registrations', 201, self::made('confirmed'));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('23', 16), 'whoAsked' => '1', 'who' => [$adult['id'], $child['id']]])->assertStatus(303);

        $this->assertSame(['sessionId' => $this->sessionId, 'attendeeIds' => [$child['id']]], $this->api->callsTo('POST', '/api/v1/people/'.$adult['id'].'/registrations')[0]['body'], 'The first ticked is the path, the rest the attendees.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations'));
    }

    public function test_where_the_list_holds_another_adult_and_the_event_asks_a_signature_each_adult_is_told_they_sign_their_own(): void
    {
        $this->signInAsMember();
        // That the session asks something to be signed is said by what it asks of a person who comes.
        $this->scriptEvent(['asks' => [['type' => 'agreements', 'words' => 'It asks you to sign Liability waiver. Each is signed once and kept on your profile.']],
            'yours' => [...self::yours(true), 'others' => [C::other(A::personSummary('adult', 'Sample Partner'))]]]);

        $this->assertInOrder($this->side(), ['Sample Partner', MemberSide::ADULTS_SIGN, 'eventRegisterButton']);
    }

    public function test_a_guardian_who_ticks_a_child_too_is_shown_the_amount_for_both_before_the_saved_card_is_charged_it(): void
    {
        $child = A::personSummary('child', 'Sample Child');
        $this->signInAsMember();
        $this->scriptEvent(['etag' => '"rd179f575e9f51f6048f133b37c608865"', 'priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null), 'guestLimit' => 2,
            'yours' => [...self::yours(true), 'others' => [C::other($child, under18: true)]]]);
        $this->scriptCard();
        $this->api->respond('POST', '/api/v1/quotePrice', 200, self::quote('classSeat', 16000));
        $this->api->respond('POST', '/api/v1/quotePrice', 200, [...self::quote('classSeat', 32000), 'creditApplied' => C::money(2000), 'amountDue' => C::money(30000)]);
        $this->assertStringContainsString('name="'.MemberSide::SHOWN_FOR_FIELD.'" value=""', $this->side());
        $form = ['idempotencyKey' => str_repeat('67', 16), 'method' => MemberSide::SAVED, 'whoAsked' => '1', 'who' => [$this->personId, $child['id']], 'guestCount' => '1', MemberSide::SHOWN_FIELD => '16000 USD', MemberSide::SHOWN_FOR_FIELD => ''];

        $this->post($this->path().'/registrations', $form)->assertStatus(303);

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations'), 'An amount for one person is never sent for two.');
        $side = $this->side();
        $this->assertSame([['type' => 'classSeat', 'thingId' => $this->sessionId], ['type' => 'classSeat', 'thingId' => $this->sessionId, 'personId' => $child['id']]], $this->api->callsTo('POST', '/api/v1/quotePrice')[1]['body']['items'] ?? null, 'The whole party is quoted, each seat for its person.');
        $this->assertInOrder($side, [RegisterForSession::PARTY_PRICED, 'Credit', '−$20.00', 'You pay', '$300.00', 'name="'.MemberSide::SHOWN_FIELD.'" value="30000 USD"', 'name="'.MemberSide::SHOWN_FOR_FIELD.'" value="'.$this->personId.','.$child['id'].'"', 'value="'.$child['id'].'" checked', 'Register and pay $300.00']);

        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, self::made('confirmed'));
        $this->post($this->path().'/registrations', [...$form, MemberSide::SHOWN_FIELD => '30000 USD', MemberSide::SHOWN_FOR_FIELD => $this->personId.','.$child['id']])->assertStatus(303);
        $this->assertSame(['sessionId' => $this->sessionId, 'attendeeIds' => [$child['id']], 'guestCount' => 1, 'expectedTotal' => ['amount' => 30000, 'currency' => 'USD']], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations')[0]['body'], 'The press is held to the amount shown for everyone it registers.');
    }

    public function test_where_the_server_names_nobody_else_a_guardian_is_shown_nothing_of_attendees_and_registers_themselves(): void
    {
        $this->signInAsMember(['guardianOf' => [A::personSummary('child', 'Sample Child')]]);
        $this->scriptEvent(['ageLines' => [['fromAge' => 0, 'untilAge' => 18, 'line' => 'notAtAll'], ['fromAge' => 18, 'untilAge' => null, 'line' => 'alone']]]);

        $side = $this->side();

        $this->assertStringContainsString('data-testid="eventRegisterButton"', $side);
        foreach (['Attendees', 'Sample Child', 'name="who[]"', 'whoAsked', 'type="checkbox"'] as $absent) {
            $this->assertStringNotContainsString($absent, $side, 'Nothing of children: '.$absent);
        }
        $this->assertStringNotContainsString('child', strtolower(strip_tags($side)));
    }

    public function test_with_nobody_ticked_nothing_is_sent_and_the_panel_asks_who_is_coming(): void
    {
        $this->signInAsMember(['guardianOf' => [A::personSummary('child', 'Sample Child')]]);
        $this->sessionId = A::id('event');

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('45', 16), 'whoAsked' => '1'])->assertStatus(303);

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations'));
        $this->scriptEvent();
        $this->assertStringContainsString(RegisterForSession::NOBODY, $this->side());
    }

    public function test_canceling_from_the_panel_says_what_the_server_gave_back(): void
    {
        $this->signInAsMember();
        $this->sessionId = A::id('event');
        $this->registrationId = A::id('registration');
        $this->api->respond('POST', '/api/v1/registrations/'.$this->registrationId.'/cancel', 200, [
            'registration' => self::registration('canceled'), 'givenBack' => C::money(16000), 'refundOrderId' => A::id('refund'),
        ]);

        $this->post($this->path().'/registrations/'.$this->registrationId.'/cancellation', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"', 'idempotencyKey' => str_repeat('67', 16)])
            ->assertStatus(303)->assertRedirect('http://localhost'.$this->path());

        $this->assertSame(str_repeat('67', 16), $this->api->callsTo('POST', '/api/v1/registrations/'.$this->registrationId.'/cancel')[0]['headers']['Idempotency-Key']);
        $this->scriptEvent();
        $this->assertStringContainsString('data-testid="done">'.Cancellations::DONE.'</div>', (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent());
    }

    public function test_cancel_on_the_panel_carries_the_tag_of_the_registration_as_yours_gives_it_and_reads_none(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(['yours' => self::yours(false, registered: 'confirmed'),
            'effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelSecondsBefore' => 172800, 'cancellationFeePercent' => 100, 'fullRefundUntil' => CarbonImmutable::now('UTC')->addDays(5)->format('Y-m-d\TH:i:s\Z'), 'registrationClosesSecondsBefore' => 0]]);
        $tag = C::yoursRegistration(A::id('registration'))['etag'];

        $side = $this->side();
        $this->api->respond('POST', '/api/v1/registrations/'.$this->registrationId.'/cancel', 200, [
            'registration' => self::registration('canceled'), 'givenBack' => C::money(16000), 'refundOrderId' => A::id('refund'),
        ]);
        $this->post($this->path().'/registrations/'.$this->registrationId.'/cancellation', ['etag' => $tag, 'idempotencyKey' => str_repeat('68', 16)])->assertStatus(303);

        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($tag).'">', $side, 'Cancel carries the tag `yours` gives with the registration.');
        $this->assertSame($tag, $this->api->callsTo('POST', '/api/v1/registrations/'.$this->registrationId.'/cancel')[0]['headers']['If-Match'] ?? null);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/registrations/'.$this->registrationId), 'No registration is read for its tag.');
    }

    public function test_a_visitor_cannot_send_either_form(): void
    {
        $this->sessionId = A::id('event');

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('89', 16)])->assertRedirect();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations'));
    }

    public function test_the_card_row_says_the_brand_or_the_type_and_the_last_four(): void
    {
        $method = PaymentsSavedMethod::fromArray(self::savedMethod(['brand' => null]));

        $this->assertSame('Card ending 4242', MemberSides::methodWords($method));
    }

    /**
     * The member's side as the session's page draws it.
     */
    private function side(): string
    {
        return self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterMember');
    }

    /**
     * Script readSession's answer: a class for everyone, in a week's time, that the member may
     * register for, with these fields in place of its own.
     *
     * @param  array<string, mixed>  $fields  Fields of the answer in place of the defaults.
     */
    private function scriptEvent(array $fields = []): void
    {
        $this->sessionId = A::id('event');
        $this->registrationId = A::id('registration');
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 200, C::session('event', 'Sample class', $starts, [
            'priceFor' => 'member',
            'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(4000), null),
            'yours' => self::yours(true),
            ...$fields,
        ]));
    }

    /**
     * What the session is to the caller, as the server answers it.
     *
     * @param  bool  $may  Whether they may register.
     * @param  ?string  $code  What is missing; null for nothing.
     * @param  string  $words  Its words.
     * @param  ?string  $registered  The state of their registration; null for none.
     * @param  ?array{0: string, 1: int}  $toSign  The agreement the server names as still to sign, by its key and the number of its current version; null for none.
     * @param  ?bool  $mayCancel  Whether the server says they may cancel now; null for whether they hold a registration.
     * @param  ?string  $fullRefundUntil  Until when the server says a cancel of their registration gives back everything; null for none.
     * @return array<string, mixed>
     */
    private static function yours(bool $may, ?string $code = null, string $words = '', ?string $registered = null, ?array $toSign = null, ?bool $mayCancel = null, ?string $fullRefundUntil = null): array
    {
        return [
            'registration' => $registered === null ? null : C::yoursRegistration(A::id('registration'), state: $registered, mayCancel: $mayCancel ?? true, fullRefundUntil: $fullRefundUntil),
            'mayRegister' => $may,
            'missing' => $code === null ? null : ['code' => $code, 'words' => $words],
            'toSign' => $toSign === null ? [] : [['etag' => '"r6a0d91b2c37e48f5a19b0c2d3e4f5a61"', 'documentId' => $toSign[0], 'versionNumber' => $toSign[1], 'title' => 'Liability waiver']],
            'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false,
        ];
    }

    /**
     * A document a class presents, as the contract gives it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  bool  $mustBeSigned  Whether it must be signed.
     * @return array<string, mixed>
     */
    private static function document(string $word, string $title, bool $mustBeSigned): array
    {
        return ['id' => A::id($word), 'etag' => '"r238c9084bd9777dbe25caaff9c4d0403"', 'title' => $title, 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => $mustBeSigned, 'linkUrl' => null];
    }

    /**
     * A purchase of one seat at the member's price, as the server answers it.
     *
     * @param  string  $purchaseId  Its id.
     * @param  string  $sessionId  Its session.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function purchase(string $purchaseId, string $sessionId, array $fields = []): array
    {
        $money = C::money(16000);

        return CreditAnswers::purchase([
            'id' => $purchaseId,
            'etag' => '"r7abd1fadc1687d4cf424b9d6a06b2f43"', 'type' => 'registration', 'state' => 'open', 'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format('Y-m-d\TH:i:s\Z'),
            'subject' => ['type' => 'event', 'id' => $sessionId, 'etag' => '"rf68072d3ba6105728aa76d299a87f10d"', 'name' => 'Sample class'], 'quantity' => 1,
            'price' => ['lines' => [['type' => 'classSeat', 'forId' => $sessionId, 'words' => 'A seat', 'listPrice' => $money, 'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]], 'beforeTax' => $money, 'tax' => C::money(0), 'total' => $money],
            'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => false, 'checkoutUse' => 'singlePayments', 'agreements' => [], 'checkoutId' => null, 'made' => [], 'unfulfilledReason' => null, 'refund' => null,
            'createdAt' => A::MOMENT, 'completedAt' => null, 'canceledAt' => null, ...$fields,
        ]);
    }

    /**
     * What startPurchaseCheckout answers: a checkout of fields for the purchase.
     *
     * @param  string  $checkoutId  The checkout.
     * @param  string  $purchaseId  The purchase.
     * @return array<string, mixed>
     */
    private static function checkoutStarted(string $checkoutId, string $purchaseId): array
    {
        $hosts = ['script' => [], 'frame' => [], 'connect' => [], 'image' => [], 'style' => [], 'font' => []];

        return ['checkout' => [
            'id' => $checkoutId,
            'etag' => '"r6ddddb4ef6231aed03b3b59f2a9685d7"', 'state' => 'open', 'purpose' => 'purchase', 'purchaseId' => $purchaseId, 'pluginId' => A::id('plugin'),
            'amount' => C::money(16000), 'savesMethod' => false, 'description' => 'Sample class', 'expiresAt' => null, 'failureReason' => null, 'paymentId' => null,
            'presentation' => ['type' => 'fields', 'scripts' => [], 'hosts' => $hosts, 'settings' => ['checkout' => 'sample-co-1', 'saveMethod' => false], 'url' => null, 'nonceAttribute' => null],
        ], 'secret' => 'aCheckoutSecretOfAtLeastOneHundredTwentyEightBits00'];
    }

    /**
     * Script the member's saved card.
     */
    private function scriptCard(): void
    {
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/paymentMethods', 200, A::list([self::savedMethod()]));
    }

    /**
     * A saved card as the server lists it.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function savedMethod(array $fields = []): array
    {
        return [
            'id' => A::id('method'),
            'etag' => '"rf13cc6191e59b377f29526fb44504541"', 'personId' => A::id('signedIn'), 'plugin' => ['id' => 'samplePayments', 'etag' => '"rb25c6b60edd8127b9ff7e37e551b5c17"', 'name' => 'samplePayments'], 'type' => 'card',
            'brand' => 'visa', 'lastFour' => '4242', 'expiryMonth' => 12, 'expiryYear' => 2040, 'savedAt' => A::MOMENT,
            'expiresBeforeNextRenewal' => false, ...$fields,
        ];
    }

    /**
     * A price quote of one line.
     *
     * @param  string  $type  The type of line.
     * @param  int  $total  Its total.
     * @return array<string, mixed>
     */
    private static function quote(string $type, int $total): array
    {
        $money = C::money($total);

        return CreditAnswers::off($money, [
            'lines' => [['type' => $type, 'forId' => A::id('event'), 'words' => 'A seat', 'listPrice' => $money, 'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]],
            'beforeTax' => $money, 'tax' => C::money(0), 'total' => $money,
        ]);
    }

    /**
     * What registerForSession answers: one registration in a state, and no charge.
     *
     * @param  string  $state  Its state.
     * @return array<string, mixed>
     */
    private static function made(string $state): array
    {
        return ['registrations' => [self::registration($state)], 'charge' => null];
    }

    /**
     * A registration as the server answers it.
     *
     * @param  string  $state  Its state.
     * @return array<string, mixed>
     */
    private static function registration(string $state): array
    {
        return [
            'id' => A::id('registration'),
            'etag' => '"rf087cd7989d9d30f4d09f2de659e3f77"', 'session' => ['id' => A::id('event'), 'etag' => '"r9e129e696ba8cbff3c098524417afe64"', 'name' => 'Sample class'],
            'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => A::personSummary('signedIn', 'Sample Member'), 'registeredByIntegrationKey' => null,
            'state' => $state, 'priceFor' => 'member', 'price' => C::money(16000), 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => $state === 'confirmed' ? A::MOMENT : null,
            'canceledAt' => $state === 'canceled' ? A::MOMENT : null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => $state !== 'canceled', 'sessionStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
        ];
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
