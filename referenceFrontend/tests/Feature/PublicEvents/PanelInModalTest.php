<?php

declare(strict_types=1);

namespace Tests\Feature\PublicEvents;

use App\Contracts\Pause;
use App\Http\Controllers\Portal\Agreements\SignAgreement;
use App\Http\Controllers\Portal\Registrations\Cancellations;
use App\Http\Controllers\Public\Events\ChargeOutcome;
use App\Http\Controllers\Public\Events\RegisterForEvent;
use App\Http\Controllers\Public\Events\ShowEvent;
use App\Http\Middleware\AnswerModal;
use App\Support\Portal\AgreementTick;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CountedPause;
use Tests\Support\CreditAnswers;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * Everything that follows a press on an event's panel stays in the panel (docs/design.md EVT-3, EVT-7,
 * AGR-5): over the calendar, where public/assets/modal.js shows the panel as a modal, and on the event's
 * own page with script off, alike. A press sent from the modal is answered either with the event's page
 * to draw in the modal (a 204 naming it, which the script reads into the modal because the panel marks
 * itself as one that stays) or with the redirect the script follows into the modal (a refusal); the
 * event's page fetched for the modal then draws, inside the panel, what the press came to: registered,
 * the card not charged, the wait for the charge with the link the script reads again, canceled, and the
 * agreement signed on its own page, which also opens in the modal. Without the header the same press goes
 * back to the event's page, which draws the same words in the same panel. Nothing is drawn at the top of
 * the page outside the panel.
 */
final class PanelInModalTest extends PortalTestCase
{
    /** The event's id. */
    private string $eventId;

    /** The charge's id. */
    private string $chargeId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(Pause::class, new CountedPause);
        $this->eventId = A::id('event');
        $this->chargeId = A::id('charge');
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function ways(): array
    {
        return ['in the modal' => [true], 'with script off' => [false]];
    }

    #[DataProvider('ways')]
    public function test_registering_is_answered_in_the_panel(bool $modal): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/eventRegistrations', 201, $this->made('ordered'));
        $this->api->answer('GET', '/api/v1/charges/'.$this->chargeId, 200, $this->charge('succeeded'));

        $this->assertBackToThePanel($this->press($modal, '/events/'.$this->eventId.'/registrations'), $modal);

        $this->scriptEvent('confirmed');
        $panel = $this->panel($modal);
        $this->assertStringContainsString('data-testid="eventYoursMark">You are registered</span>', $panel);
        $this->assertStringContainsString('Your registration</h2>', $panel);
        $this->assertSame(1, substr_count($panel, 'data-testid="eventYoursMark">You are registered'), 'After paying, the panel says it once in its mark.');
        $this->assertSame(1, substr_count($panel, 'data-testid="done">'.RegisterForEvent::DONE), 'What the press did is the panel\'s notice, once.');
    }

    #[DataProvider('ways')]
    public function test_a_card_not_charged_is_drawn_in_the_panel_with_the_form_to_try_again(bool $modal): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/eventRegistrations', 201, $this->made('ordered'));
        $this->api->answer('GET', '/api/v1/charges/'.$this->chargeId, 200, $this->charge('failed', 'neverWorks'));

        $this->press($modal, '/events/'.$this->eventId.'/registrations')->assertStatus(303)->assertRedirect('http://localhost/events/'.$this->eventId);

        $this->scriptEvent(null);
        $panel = $this->panel($modal);
        $this->assertStringContainsString('data-code="'.RegisterForEvent::NOT_CHARGED.'"', $panel);
        $this->assertStringContainsString(e(ChargeOutcome::DECLINED), $panel);
        $this->assertStringContainsString('data-testid="eventRegisterForm"', $panel);
    }

    #[DataProvider('ways')]
    public function test_the_wait_for_the_charge_is_drawn_in_the_panel_with_a_link_back_to_the_panel(bool $modal): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/eventRegistrations', 201, $this->made('ordered'));
        $this->api->fallback('GET', '/api/v1/charges/'.$this->chargeId, 200, $this->charge('sending'));

        $this->assertBackToThePanel($this->press($modal, '/events/'.$this->eventId.'/registrations'), $modal);

        $this->scriptEvent('awaitingPayment');
        $panel = $this->panel($modal);
        $this->assertStringContainsString(e(ChargeOutcome::WAITING), $panel);
        $this->assertStringContainsString('data-mh-read-again-for="'.$this->chargeId.'"', $panel);
        $this->assertStringContainsString('href="/events/'.$this->eventId.'" data-testid="eventCheckAgain">Check again</a>', $panel, 'The link is the panel\'s own page, which the modal reads again in itself.');
    }

    #[DataProvider('ways')]
    public function test_canceling_is_answered_in_the_panel(bool $modal): void
    {
        $this->signInAsMember();
        $registrationId = A::id('registration');
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.$registrationId.'/cancel', 200, [
            'registration' => $this->made('ordered')['registrations'][0], 'givenBack' => C::money(2000), 'refundOrderId' => A::id('refund'),
        ]);

        $this->assertBackToThePanel($this->press($modal, '/events/'.$this->eventId.'/registrations/'.$registrationId.'/cancellation', ['etag' => '"r0a0b0c0d0e0f00112233445566778899"']), $modal);

        $this->scriptEvent(null);
        $this->assertStringContainsString(Cancellations::DONE.' $20.00 is being refunded to the payment method you used.', $this->panel($modal));
    }

    #[DataProvider('ways')]
    public function test_the_panel_offers_the_agreement_by_a_link_that_opens_in_the_same_modal(bool $modal): void
    {
        $this->signInAsMember();
        $this->scriptEvent(null, toSign: true);

        $this->assertStringContainsString('href="/portal/agreements/liabilityWaiverxxxxxxx/versions/3?event='.$this->eventId.'" data-mh-modal="" data-mh-target="eventYours">Sign it now</a>', $this->panel($modal));
    }

    #[DataProvider('ways')]
    public function test_the_agreement_page_opens_in_the_modal_and_signing_it_comes_back_to_the_panel(bool $modal): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/documents/'.A::id('liabilityWaiver'), 200, A::agreement('liabilityWaiver', 3));
        $this->api->answer('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3', 200, A::agreementVersion('liabilityWaiver', 3, 'You take part at your own risk.'));

        $page = HTMLDocument::createFromString((string) $this->get('/portal/agreements/liabilityWaiverxxxxxxx/versions/3?event='.$this->eventId, $modal ? [AnswerModal::HEADER => '1'] : [])->assertOk()->getContent(), LIBXML_NOERROR);
        $body = $page->querySelector('[data-mh-modal-body]');
        $this->assertNotNull($body, 'The signing page is one part the modal takes.');
        $this->assertSame('agreementTitle', $body->getAttribute('data-mh-modal-title-id'));
        $this->assertNotNull($body->querySelector('#agreementTitle'), 'Its title is in it, named by the id the modal reads.');
        $this->assertNotNull($body->querySelector('[data-testid="agreementSignForm"]'));
        $this->assertNotNull($body->querySelector('a[href="http://localhost/events/'.$this->eventId.'"]'), 'Its way back is the panel\'s page, which the modal reads in itself.');

        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 201, [
            'id' => A::id('signature'),
            'etag' => '"rbcaee50794805fb0b6df2fc6eb605aea"', 'personId' => $this->personId, 'documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'guardianPersonId' => null, 'signer' => 'person', 'place' => 'portal', 'credentialType' => null, 'nameAsSigned' => 'Sample Member', 'signedAt' => A::MOMENT, 'voided' => false, 'hasScan' => false, 'counts' => true,
        ]);
        $this->assertBackToThePanel($this->press($modal, '/portal/agreements/liabilityWaiverxxxxxxx/versions/3/signature', [AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member', 'event' => $this->eventId]), $modal);

        $this->scriptEvent(null);
        $panel = $this->panel($modal);
        $this->assertStringContainsString('data-testid="done">'.SignAgreement::DONE.'</div>', $panel);
        $this->assertStringNotContainsString('Sign it now', $panel);
    }

    public function test_signing_the_agreement_in_the_modal_over_the_events_own_page_redraws_the_members_side(): void
    {
        $this->signInAsMember();
        $page = url('/events/'.$this->eventId);
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 201, [
            'id' => A::id('signature'),
            'etag' => '"rbcaee50794805fb0b6df2fc6eb605aea"', 'personId' => $this->personId, 'documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'guardianPersonId' => null, 'signer' => 'person', 'place' => 'portal', 'credentialType' => null, 'nameAsSigned' => 'Sample Member', 'signedAt' => A::MOMENT, 'voided' => false, 'hasScan' => false, 'counts' => true,
        ]);

        $this->call('POST', '/portal/agreements/liabilityWaiverxxxxxxx/versions/3/signature', [AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member', 'event' => $this->eventId, 'idempotencyKey' => str_repeat('cd', 16)], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $this->scriptEvent(null);
        $html = (string) $this->get('/events/'.$this->eventId, InPlace::read(ShowEvent::YOURS))->assertOk()->getContent();

        $side = InPlace::part($html, ShowEvent::YOURS);
        $this->assertStringContainsString('data-testid="done">'.SignAgreement::DONE.'</div>', $html);
        $this->assertStringNotContainsString('Sign it now', $side);
    }

    /**
     * Send a form of the panel, with the modal's header or without it.
     *
     * @param  bool  $modal  Whether it is sent from the modal.
     * @param  string  $path  The form's address.
     * @param  array<string, string>  $fields  Its fields beside the idempotency key.
     * @return TestResponse<Response>
     */
    private function press(bool $modal, string $path, array $fields = []): TestResponse
    {
        return $this->from('/events/'.$this->eventId)->post($path, ['idempotencyKey' => str_repeat('ab', 16), ...$fields], $modal ? [AnswerModal::HEADER => '1'] : []);
    }

    /**
     * Assert that the answer sends the browser back to the event's page: from the modal, a 204 that names
     * it, which the script reads into the modal; with script off, a 303 to it.
     *
     * @param  TestResponse<Response>  $answer  The answer of the press.
     * @param  bool  $modal  Whether it was sent from the modal.
     */
    private function assertBackToThePanel(TestResponse $answer, bool $modal): void
    {
        $page = 'http://localhost/events/'.$this->eventId;
        if ($modal) {
            $answer->assertStatus(204)->assertHeader(AnswerModal::GO_HEADER, $page)->assertHeaderMissing('Location');

            return;
        }
        $answer->assertStatus(303)->assertRedirect($page);
    }

    /**
     * The event's panel as the page draws it, fetched for the modal or opened by its address: the one
     * part the modal takes, which marks itself as one that stays. Nothing of what a press did is drawn
     * outside it, and fetched for the modal no calendar is read.
     *
     * @param  bool  $modal  Whether it is fetched for the modal.
     */
    private function panel(bool $modal): string
    {
        $before = count($this->api->callsTo('GET', '/api/v1/events'));
        $html = (string) $this->get('/events/'.$this->eventId, $modal ? [AnswerModal::HEADER => '1'] : [])->assertOk()->getContent();
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $bodies = $document->querySelectorAll('[data-mh-modal-body]');
        $this->assertCount(1, $bodies);
        $body = $bodies->item(0);
        $this->assertNotNull($body);
        $this->assertSame('eventPanel', $body->getAttribute('id'));
        $this->assertTrue($body->hasAttribute('data-mh-modal-stays'), 'The panel draws the answers of its forms in itself.');
        $done = $document->querySelectorAll('[data-testid="done"]');
        $this->assertLessThanOrEqual(1, $done->length, 'What a press did is said once.');
        $this->assertTrue($done->length === 0 || $body->contains($done->item(0)), 'What a press did is said in the panel, never outside it.');
        if ($modal) {
            $this->assertCount($before, $this->api->callsTo('GET', '/api/v1/events'), 'Fetched for the modal, no calendar is read.');
        }

        return $document->saveHtml($body);
    }

    /**
     * Script readEvent: a priced class the member is registered for, in this state, or may register for.
     *
     * @param  ?string  $state  Their registration's state; null for none, so they may register.
     * @param  bool  $toSign  Whether the server names the agreement as still to sign.
     */
    private function scriptEvent(?string $state, bool $toSign = false): void
    {
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->answer('GET', '/api/v1/events/'.$this->eventId, 200, C::event('event', 'Sample class', $starts, [
            'priceFor' => 'member',
            'pricingLevels' => PricingLevelAnswers::one(C::money(2000), C::money(3500), null),
            'yours' => [
                'registration' => $state === null ? null : C::yoursRegistration(A::id('registration'), state: $state), 'mayRegister' => $state === null,
                'missing' => null, 'toSign' => $toSign ? [['documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'title' => 'Liability waiver']] : [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false,
            ],
        ]));
        if ($state === null) {
            $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/paymentMethods', 200, A::list([[
                'id' => A::id('method'),
                'etag' => '"rc334dc48534c9eaeacbe0a8bd45fc752"', 'personId' => $this->personId, 'plugin' => ['id' => 'samplePayments', 'etag' => '"rf33d8524da6518cc0d6e7f5fddafdbd3"', 'name' => 'samplePayments'], 'type' => 'card',
                'brand' => 'visa', 'lastFour' => '4242', 'expiryMonth' => 12, 'expiryYear' => (int) CarbonImmutable::now()->addYears(3)->format('Y'), 'savedAt' => A::MOMENT,
                'runsOutBeforeNextRenewal' => false,
            ]]));
            $money = C::money(2000);
            $this->api->answer('POST', '/api/v1/quotePrice', 200, CreditAnswers::off($money, [
                'lines' => [['type' => 'classSeat', 'forId' => $this->eventId, 'words' => 'A seat', 'listPrice' => $money, 'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]],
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
                'etag' => '"r685d835663bbccda7406d59eea5d8e9f"', 'event' => ['id' => $this->eventId, 'etag' => '"r27b62daff9ae8488e7587015fc0dba07"', 'name' => 'Sample class'],
                'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => A::personSummary('signedIn', 'Sample Member'), 'registeredByIntegrationKey' => null,
                'state' => 'awaitingPayment', 'priceFor' => 'member', 'price' => C::money(2000), 'invoiceId' => A::id('invoice'), 'withoutCharge' => false,
                'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => null, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => true, 'eventStartsAt' => null, 'mayCancelUntil' => null, 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'heldUp' => [], 'noShow' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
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
