<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessions;

use App\Contracts\Pause;
use App\Http\Controllers\Portal\Agreements\SignAgreement;
use App\Http\Controllers\Public\Sessions\ChargeOutcome;
use App\Http\Controllers\Public\Sessions\RegisterForSession;
use App\Http\Controllers\Public\Sessions\ShowSession;
use App\Http\Middleware\RespondToModal;
use App\Support\Portal\AgreementTick;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CountedPause;
use Tests\Support\CreditAnswers;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * Everything that follows a press on a session's own page is drawn on that page (docs/design.md EVT-3,
 * EVT-7, AGR-5): a press goes back to the session's page, which draws what it came to in the registration
 * panel: registered, the card not charged, the wait for the charge with the link the part reads again,
 * canceled, and the agreement signed on its own page, which opens in the modal over the page. What a
 * press did is said once.
 */
final class SessionPagePressesTest extends PortalTestCase
{
    /** The session's id. */
    private string $sessionId;

    /** The charge's id. */
    private string $chargeId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(Pause::class, new CountedPause);
        $this->sessionId = A::id('event');
        $this->chargeId = A::id('charge');
    }

    public function test_registering_is_answered_in_the_panel(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, $this->made('ordered'));
        $this->api->respond('GET', '/api/v1/charges/'.$this->chargeId, 200, $this->charge('succeeded'));

        $this->assertBackToThePanel($this->press('/sessions/'.$this->sessionId.'/registrations'));

        $this->scriptEvent('confirmed');
        $panel = $this->panel();
        $this->assertStringContainsString('data-testid="eventYoursMark">You are registered</span>', $panel);
        $this->assertStringContainsString('Your registration</h2>', $panel);
        $this->assertSame(1, substr_count($panel, 'data-testid="eventYoursMark">You are registered'), 'After paying, the panel says it once in its mark.');
        $this->assertSame(1, substr_count($panel, 'data-testid="done">'.RegisterForSession::DONE), 'What the press did is the panel\'s notice, once.');
    }

    public function test_a_card_not_charged_is_drawn_in_the_panel_with_the_form_to_try_again(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, $this->made('ordered'));
        $this->api->respond('GET', '/api/v1/charges/'.$this->chargeId, 200, $this->charge('failed', 'neverWorks'));

        $this->press('/sessions/'.$this->sessionId.'/registrations')->assertStatus(303)->assertRedirect('http://localhost/sessions/'.$this->sessionId);

        $this->scriptEvent(null);
        $panel = $this->panel();
        $this->assertStringContainsString('data-code="'.RegisterForSession::NOT_CHARGED.'"', $panel);
        $this->assertStringContainsString(e(ChargeOutcome::DECLINED), $panel);
        $this->assertStringContainsString('data-testid="eventRegisterForm"', $panel);
    }

    public function test_the_wait_for_the_charge_is_drawn_in_the_panel_with_a_link_back_to_the_panel(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, $this->made('ordered'));
        $this->api->fallback('GET', '/api/v1/charges/'.$this->chargeId, 200, $this->charge('sending'));

        $this->assertBackToThePanel($this->press('/sessions/'.$this->sessionId.'/registrations'));

        $this->scriptEvent('awaitingPayment');
        $panel = $this->panel();
        $this->assertStringContainsString(e(ChargeOutcome::WAITING), $panel);
        $this->assertStringContainsString('data-mh-read-again-for="'.$this->chargeId.'"', $panel);
        $this->assertStringContainsString('href="/sessions/'.$this->sessionId.'" data-testid="eventCheckAgain">Check again</a>', $panel, 'The link reads the session\'s own page again.');
    }

    public function test_canceling_is_answered_in_the_panel(): void
    {
        $this->signInAsMember();
        $registrationId = A::id('registration');
        $this->api->respond('POST', '/api/v1/registrations/'.$registrationId.'/cancel', 200, [
            'registration' => $this->made('ordered')['registrations'][0], 'givenBack' => C::money(2000), 'refundOrderId' => A::id('refund'),
        ]);

        $this->assertBackToThePanel($this->press('/sessions/'.$this->sessionId.'/registrations/'.$registrationId.'/cancellation', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"']));

        $this->scriptEvent(null);
        $this->assertStringContainsString('$20.00 is being refunded to the payment method you used.', $this->panel(), 'The side drawn again says what is refunded and how.');
    }

    public function test_the_panel_offers_the_agreement_by_a_link_that_opens_in_the_modal_and_redraws_the_members_side(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(null, toSign: true);

        $this->assertStringContainsString('href="/portal/agreements/liabilityWaiverxxxxxxx/versions/3?session='.$this->sessionId.'" data-mh-modal="" data-mh-target="eventYours">Sign it now</a>', $this->panel());
    }

    public function test_the_agreement_page_opens_in_the_modal_and_signing_it_comes_back_to_the_panel(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('liabilityWaiver'), 200, A::agreement('liabilityWaiver', 3));
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3', 200, A::agreementVersion('liabilityWaiver', 3, 'You take part at your own risk.'));

        $page = HTMLDocument::createFromString((string) $this->get('/portal/agreements/liabilityWaiverxxxxxxx/versions/3?session='.$this->sessionId, [])->assertOk()->getContent(), LIBXML_NOERROR);
        $body = $page->querySelector('[data-mh-modal-body]');
        $this->assertNotNull($body, 'The signing page is one part the modal takes.');
        $this->assertSame('agreementTitle', $body->getAttribute('data-mh-modal-title-id'));
        $this->assertNotNull($body->querySelector('#agreementTitle'), 'Its title is in it, named by the id the modal reads.');
        $this->assertNotNull($body->querySelector('[data-testid="agreementSignForm"]'));
        $this->assertNotNull($body->querySelector('a[href="http://localhost/sessions/'.$this->sessionId.'"]'), 'Its way back is the session\'s page.');

        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 201, [
            'id' => A::id('signature'),
            'etag' => '"rbcaee50794805fb0b6df2fc6eb605aea"', 'personId' => $this->personId, 'documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'guardianPersonId' => null, 'signer' => 'person', 'place' => 'portal', 'credentialType' => null, 'nameAsSigned' => 'Sample Member', 'signedAt' => A::MOMENT, 'voided' => false, 'hasScan' => false, 'counts' => true,
        ]);
        $this->assertBackToThePanel($this->press('/portal/agreements/liabilityWaiverxxxxxxx/versions/3/signature', [AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member', 'session' => $this->sessionId]));

        $this->scriptEvent(null);
        $panel = $this->panel();
        $this->assertStringContainsString('data-testid="done">'.SignAgreement::DONE.'</div>', $panel);
        $this->assertStringNotContainsString('Sign it now', $panel);
    }

    public function test_signing_the_agreement_in_the_modal_over_the_events_own_page_redraws_the_members_side(): void
    {
        $this->signInAsMember();
        $page = url('/sessions/'.$this->sessionId);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 201, [
            'id' => A::id('signature'),
            'etag' => '"rbcaee50794805fb0b6df2fc6eb605aea"', 'personId' => $this->personId, 'documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'guardianPersonId' => null, 'signer' => 'person', 'place' => 'portal', 'credentialType' => null, 'nameAsSigned' => 'Sample Member', 'signedAt' => A::MOMENT, 'voided' => false, 'hasScan' => false, 'counts' => true,
        ]);

        $this->call('POST', '/portal/agreements/liabilityWaiverxxxxxxx/versions/3/signature', [AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member', 'session' => $this->sessionId, 'idempotencyKey' => str_repeat('cd', 16)], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->scriptEvent(null);
        $html = (string) $this->get('/sessions/'.$this->sessionId, InPlace::read(ShowSession::YOURS))->assertOk()->getContent();

        $side = InPlace::part($html, ShowSession::YOURS);
        $this->assertStringContainsString('data-testid="done">'.SignAgreement::DONE.'</div>', $html);
        $this->assertStringNotContainsString('Sign it now', $side);
    }

    /**
     * Send a form of the page.
     *
     * @param  string  $path  The form's address.
     * @param  array<string, string>  $fields  Its fields beside the idempotency key.
     * @return TestResponse<Response>
     */
    private function press(string $path, array $fields = []): TestResponse
    {
        return $this->from('/sessions/'.$this->sessionId)->post($path, ['idempotencyKey' => str_repeat('ab', 16), ...$fields], []);
    }

    /**
     * Assert that the answer sends the browser back to the session's page.
     *
     * @param  TestResponse<Response>  $response  The answer of the press.
     */
    private function assertBackToThePanel(TestResponse $response): void
    {
        $response->assertStatus(303)->assertRedirect('http://localhost/sessions/'.$this->sessionId);
    }

    /**
     * The session's own page as it is drawn, the registration panel and the facts in it. What a press did
     * is said once.
     */
    private function panel(): string
    {
        $html = (string) $this->get('/sessions/'.$this->sessionId)->assertOk()->getContent();
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $page = $document->getElementById('eventPanel');
        $this->assertNotNull($page);
        $this->assertNull($document->querySelector('[data-mh-modal-body]'), 'The session\'s page is a page of its own, never a modal\'s body.');
        $this->assertLessThanOrEqual(1, $document->querySelectorAll('[data-testid="done"]')->length, 'What a press did is said once.');

        return (string) $document->saveHtml();
    }

    /**
     * Script readSession: a priced class the member is registered for, in this state, or may register for.
     *
     * @param  ?string  $state  Their registration's state; null for none, so they may register.
     * @param  bool  $toSign  Whether the server names the agreement as still to sign.
     */
    private function scriptEvent(?string $state, bool $toSign = false): void
    {
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 200, C::session('event', 'Sample class', $starts, [
            'priceFor' => 'member',
            'pricingLevels' => PricingLevelAnswers::one(C::money(2000), C::money(3500), null),
            'yours' => [
                'registration' => $state === null ? null : C::yoursRegistration(A::id('registration'), state: $state), 'mayRegister' => $state === null,
                'missing' => null, 'toSign' => $toSign ? [['documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'title' => 'Liability waiver']] : [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false,
            ],
        ]));
        if ($state === null) {
            $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/paymentMethods', 200, A::list([[
                'id' => A::id('method'),
                'etag' => '"rc334dc48534c9eaeacbe0a8bd45fc752"', 'personId' => $this->personId, 'plugin' => ['id' => 'samplePayments', 'etag' => '"rf33d8524da6518cc0d6e7f5fddafdbd3"', 'name' => 'samplePayments'], 'type' => 'card',
                'brand' => 'visa', 'lastFour' => '4242', 'expiryMonth' => 12, 'expiryYear' => (int) CarbonImmutable::now()->addYears(3)->format('Y'), 'savedAt' => A::MOMENT,
                'expiresBeforeNextRenewal' => false,
            ]]));
            $money = C::money(2000);
            $this->api->respond('POST', '/api/v1/quotePrice', 200, CreditAnswers::off($money, [
                'lines' => [['type' => 'classSeat', 'forId' => $this->sessionId, 'words' => 'A seat', 'listPrice' => $money, 'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]],
                'beforeTax' => $money, 'tax' => C::money(0), 'total' => $money,
            ]));
        }
    }

    /**
     * What registering made: the member's registration awaiting payment, and the charge in this state.
     *
     * @param  string  $state  The charge's state.
     * @return array{registrations: list<array<string, mixed>>, charge: array<string, mixed>}
     */
    private function made(string $state): array
    {
        return [
            'registrations' => [[
                'id' => A::id('registration'),
                'etag' => '"r685d835663bbccda7406d59eea5d8e9f"', 'session' => ['id' => $this->sessionId, 'etag' => '"r27b62daff9ae8488e7587015fc0dba07"', 'name' => 'Sample class'],
                'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => A::personSummary('signedIn', 'Sample Member'), 'registeredByIntegrationKey' => null,
                'state' => 'awaitingPayment', 'priceFor' => 'member', 'price' => C::money(2000), 'invoiceId' => A::id('invoice'), 'withoutCharge' => false,
                'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => null, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => true, 'sessionStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
            ]],
            'charge' => $this->charge($state),
        ];
    }

    /**
     * The charge as readCharge answers it.
     *
     * @param  string  $state  Where it stands.
     * @param  ?string  $reason  Why it failed; null unless it did.
     * @return array<string, mixed>
     */
    private function charge(string $state, ?string $reason = null): array
    {
        $settled = in_array($state, ['succeeded', 'failed', 'dropped'], true);

        return [
            'id' => $this->chargeId,
            'etag' => '"r78a1cfdf2a47d28b1d4e79d660b72d3f"', 'payer' => A::personSummary('signedIn', 'Sample Member'), 'state' => $state, 'stuck' => false,
            'amount' => C::money(2000), 'description' => 'Sample class', 'lines' => [], 'paymentMethodId' => A::id('method'),
            'orderedAt' => A::MOMENT, 'settledAt' => $settled ? A::MOMENT : null, 'paymentId' => $state === 'succeeded' ? A::id('payment') : null,
            'failureReason' => $reason, 'purchaseId' => null,
        ];
    }
}
