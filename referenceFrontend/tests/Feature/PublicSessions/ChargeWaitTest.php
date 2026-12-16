<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessions;

use App\Contracts\Pause;
use App\Http\Controllers\Public\Sessions\ChargeOutcome;
use App\Http\Controllers\Public\Sessions\ChargeWait;
use App\Http\Controllers\Public\Sessions\RegisterForSession;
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
use Tests\Support\PricingLevelAnswers;

/**
 * The press that registers and charges the saved card waits for the charge (docs/design.md PAY-16,
 * EVT-3): the server orders it and a worker carries it out, so the press reads it, a short pause apart,
 * and answers only once it is settled. Settled on a later read, the panel says the person is registered;
 * failed, that the card was not charged and what to do; never settled while the press waits, that it is
 * taking longer than usual and nothing needs paying again, with a link and a script that check again, and
 * the page then reads the charge until it is settled. A check again never sends the registration again.
 */
final class ChargeWaitTest extends PortalTestCase
{
    /** The session's id. */
    private string $sessionId;

    /** The charge's id. */
    private string $chargeId;

    /** The pause the press waits with. */
    private CountedPause $pause;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->pause = new CountedPause;
        $this->app->instance(Pause::class, $this->pause);
        $this->sessionId = A::id('event');
        $this->chargeId = A::id('charge');
    }

    public function test_a_charge_settled_on_the_second_read_is_said_as_registered_on_the_panel(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, $this->made('ordered'));
        $this->api->respond('GET', '/api/v1/charges/'.$this->chargeId, 200, $this->charge('pending'));
        $this->api->respond('GET', '/api/v1/charges/'.$this->chargeId, 200, $this->charge('succeeded'));

        $this->press()->assertSessionHas('admin.done', RegisterForSession::DONE)->assertSessionMissing(ChargeWait::SESSION.'.'.$this->sessionId);

        $this->assertCount(2, $this->api->callsTo('GET', '/api/v1/charges/'.$this->chargeId), 'It stops reading once the charge is settled.');
        $this->assertSame([ChargeWait::PAUSE_MILLISECONDS, ChargeWait::PAUSE_MILLISECONDS], $this->pause->asked);
        $this->scriptEvent('confirmed');
        $side = $this->side();
        $this->assertStringContainsString('Your registration</h2>', $side);
        $this->assertStringNotContainsString('You are registered', $side, 'The panel\'s mark says it, and the side does not say it again.');
    }

    /**
     * @return array<string, array{0: string, 1: ?string, 2: string}>
     */
    public static function notCharged(): array
    {
        return [
            'declined' => ['failed', 'neverWorks', ChargeOutcome::DECLINED],
            'try later' => ['failed', 'tryAgainLater', ChargeOutcome::TRY_LATER],
            'the bank asks' => ['failed', 'payerMustAct', ChargeOutcome::ASK_THE_BANK],
            'the company failed' => ['failed', 'providerFault', ChargeOutcome::TRY_LATER],
            'dropped' => ['dropped', null, ChargeOutcome::NOT_TAKEN],
        ];
    }

    #[DataProvider('notCharged')]
    public function test_a_charge_that_fails_says_the_card_was_not_charged_and_what_to_do(string $state, ?string $reason, string $words): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, $this->made('ordered'));
        $this->api->respond('GET', '/api/v1/charges/'.$this->chargeId, 200, $this->charge($state, $reason));

        $this->press()->assertSessionMissing('admin.done')->assertSessionMissing(ChargeWait::SESSION.'.'.$this->sessionId);

        $this->scriptEvent(null);
        $side = $this->side();
        $this->assertStringContainsString('data-code="'.RegisterForSession::NOT_CHARGED.'"', $side);
        $this->assertStringContainsString(e($words), $side);
        $this->assertStringNotContainsString(RegisterForSession::DONE, $side);
        $this->assertStringContainsString('data-testid="eventRegisterForm"', $side, 'The person may try again.');
    }

    public function test_a_charge_never_settled_while_the_press_waits_is_checked_again_until_it_is_and_nothing_is_sent_twice(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, $this->made('ordered'));
        $this->api->respond('GET', '/api/v1/charges/'.$this->chargeId, 200, $this->charge('sending'));

        $this->press()->assertSessionMissing('admin.done')->assertSessionHas(ChargeWait::SESSION.'.'.$this->sessionId, $this->chargeId);

        $this->assertCount(ChargeWait::READS - 1, $this->api->callsTo('GET', '/api/v1/charges/'.$this->chargeId), 'The answer of the press is the first read.');
        $this->scriptEvent('awaitingPayment');
        $here = $this->sessionPage('/sessions/'.$this->sessionId);
        $side = $this->side();
        $this->assertStringContainsString(e(ChargeOutcome::WAITING), $side);
        $this->assertStringContainsString('href="'.$here.'" data-testid="eventCheckAgain">Check again</a>', $side);
        $this->assertStringNotContainsString('checkAgain.js', $side, 'The parts\' script reads the side again.');
        $this->assertStringContainsString('data-mh-read-again-for="'.$this->chargeId.'"', $side);
        $this->assertStringNotContainsString('<form', $side, 'Nothing to press that would charge again.');

        $this->api->respond('GET', '/api/v1/charges/'.$this->chargeId, 200, $this->charge('succeeded'));
        $this->scriptEvent('awaitingPayment');
        $this->assertStringContainsString(e(ChargeOutcome::WAITING), $this->side(), 'A check while it is still being settled says so again.');
        $this->scriptEvent('confirmed');
        $side = $this->side();
        $this->assertStringNotContainsString('You are registered', $side, 'The panel\'s mark says it, and the side does not say it again.');
        $this->assertStringNotContainsString('data-testid="eventDone"', $side);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations'), 'A check again never registers again.');

        $this->scriptEvent('confirmed');
        $this->assertStringNotContainsString(RegisterForSession::DONE, $this->side(), 'Once said, the charge is forgotten.');
    }

    public function test_a_charge_the_server_refuses_at_the_records_is_taken_as_gone_and_not_waited_on(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, $this->made('ordered'));
        $this->api->respond('GET', '/api/v1/charges/'.$this->chargeId, 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'payments.charge.view'));

        $this->press()->assertSessionMissing('admin.done')->assertSessionMissing(ChargeWait::SESSION.'.'.$this->sessionId);

        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/charges/'.$this->chargeId), 'A charge refused is not read again.');
    }

    public function test_a_press_sent_again_carries_the_first_key_and_waits_on_the_first_charge(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, $this->made('ordered'));
        $this->api->respond('GET', '/api/v1/charges/'.$this->chargeId, 200, $this->charge('succeeded'));

        $this->press();
        $this->press();

        $calls = $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations');
        $this->assertSame([str_repeat('ab', 16), str_repeat('ab', 16)], array_map(static fn (array $call): string => $call['headers']['Idempotency-Key'], $calls));
    }

    /**
     * Press the button that registers, with the key the panel drew.
     *
     * @return TestResponse<Response>
     */
    private function press(): TestResponse
    {
        return $this->from('/sessions/'.$this->sessionId)->post('/sessions/'.$this->sessionId.'/registrations', ['idempotencyKey' => str_repeat('ab', 16)])
            ->assertStatus(303)->assertRedirect('http://localhost/sessions/'.$this->sessionId);
    }

    /**
     * Script readSession: a priced class the member is registered for, in this state, or may register for.
     *
     * @param  ?string  $state  Their registration's state; null for none, so they may register.
     */
    private function scriptEvent(?string $state): void
    {
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 200, C::session('event', 'Sample class', $starts, [
            'priceFor' => 'member',
            'pricingLevels' => PricingLevelAnswers::one(C::money(2000), C::money(3500), null),
            'yours' => ['registration' => $state === null ? null : C::yoursRegistration(A::id('registration'), state: $state), 'mayRegister' => $state === null, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false],
        ]));
        if ($state === null) {
            $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/paymentMethods', 200, A::list([[
                'id' => A::id('method'),
                'etag' => '"r15a923cbaeafc4b8552144fbcaadc2fa"', 'personId' => $this->personId, 'plugin' => ['id' => 'samplePayments', 'etag' => '"re41d9d73cb49a8fd822c15ecd99ee07b"', 'name' => 'samplePayments'], 'type' => 'card',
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
     * The member's side of the panel, as the session's page draws it.
     */
    private function side(): string
    {
        $document = HTMLDocument::createFromString((string) $this->get($this->sessionPage('/sessions/'.$this->sessionId))->assertOk()->getContent(), LIBXML_NOERROR);
        $element = $document->getElementById('eventRegisterMember');
        $this->assertNotNull($element, 'The page draws the member\'s side.');

        return $document->saveHtml($element);
    }

    /**
     * What registering made: the member's registration awaiting payment, and the charge in this state.
     *
     * @param  string  $state  The charge's state.
     * @return array<string, mixed>
     */
    private function made(string $state): array
    {
        return [
            'registrations' => [[
                'id' => A::id('registration'),
                'etag' => '"r6bef2c01b75090c3fb6650950a32d938"', 'session' => ['id' => $this->sessionId, 'etag' => '"r1ca2d4251ea6d45a9f335105e55b59f0"', 'name' => 'Sample class'],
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
            'etag' => '"r90f6bc2d1d177a33f0d14a7d2794c18c"', 'payer' => A::personSummary('signedIn', 'Sample Member'), 'state' => $state, 'stuck' => false,
            'amount' => C::money(2000), 'description' => 'Sample class', 'lines' => [], 'paymentMethodId' => A::id('method'),
            'orderedAt' => A::MOMENT, 'settledAt' => $settled ? A::MOMENT : null, 'paymentId' => $state === 'succeeded' ? A::id('payment') : null,
            'failureReason' => $reason, 'purchaseId' => null,
        ];
    }
}
