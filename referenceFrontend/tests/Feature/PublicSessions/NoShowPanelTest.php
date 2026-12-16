<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessions;

use App\Http\Controllers\Portal\NoShows\NoShowAppealForm;
use App\Http\Controllers\Public\Sessions\ShowSession;
use App\Http\Middleware\RespondToModal;
use Carbon\CarbonImmutable;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * The panel of a missed class, as its registrant reads it (docs/design.md EVT-21, EVT-22), with the client
 * faked: "No-show", or "Excused", under the registration, Appeal beside it while it may be appealed and no
 * appeal is on file, and the appeal's status in its place once one is; nothing where the server marks no
 * no-show; and Appeal's modal, opened from the panel, which comes back to the session's page and redraws the
 * panel's side with the notice.
 */
final class NoShowPanelTest extends PortalTestCase
{
    /** The missed class's id. */
    private string $sessionId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->sessionId = A::id('missedEvent');
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([]));
    }

    public function test_the_panel_says_no_show_and_offers_appeal_while_it_may_be_appealed(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(self::noShow());

        $side = $this->side();

        $this->assertStringContainsString('data-testid="eventNoShow">No-show', $side);
        $this->assertStringContainsString('href="http://localhost/portal/no-shows/'.A::id('missed').'/appeal?from=session&amp;sessionId='.$this->sessionId.'" data-mh-modal="" data-mh-target="'.ShowSession::YOURS.'" data-testid="eventAppeal">Appeal</a>', $side);
    }

    public function test_the_panel_says_excused_or_the_appeals_status_and_offers_no_appeal_once_one_is_on_file_or_the_day_passed(): void
    {
        $cases = [
            'excused' => [self::noShow(['counts' => false, 'step' => null, 'excusedAt' => A::MOMENT, 'appealUntil' => null]), 'Excused', null],
            'sent' => [self::noShow(['appeal' => ['id' => A::id('appeal'), 'etag' => '"r97d42a4ba48fcb2314e5f4fdcc6ccac7"', 'status' => 'pending']]), 'No-show', 'Appeal sent'],
            'granted' => [self::noShow(['appeal' => ['id' => A::id('appeal'), 'etag' => '"r97d42a4ba48fcb2314e5f4fdcc6ccac7"', 'status' => 'granted']]), 'No-show', 'Appeal granted'],
            'declined' => [self::noShow(['appeal' => ['id' => A::id('appeal'), 'etag' => '"r97d42a4ba48fcb2314e5f4fdcc6ccac7"', 'status' => 'declined']]), 'No-show', 'Appeal declined'],
            'late' => [self::noShow(['appealUntil' => self::at('-1 hour')]), 'No-show', null],
        ];
        foreach ($cases as $name => [$noShow, $words, $status]) {
            $this->drawAfresh();
            $this->signInAsMember();
            $this->scriptEvent($noShow);

            $side = $this->side();

            $this->assertStringContainsString('data-testid="eventNoShow">'.$words, $side, $name);
            $this->assertStringNotContainsString('data-testid="eventAppeal"', $side, $name);
            if ($status === null) {
                $this->assertStringNotContainsString('eventAppealStatus', $side, $name);
            } else {
                $this->assertStringContainsString('data-testid="eventAppealStatus">'.$status.'</span>', $side, $name);
            }
        }
    }

    public function test_the_panel_says_nothing_of_a_no_show_where_the_server_marks_none(): void
    {
        $this->signInAsMember();
        $this->scriptEvent(null);

        $this->assertStringNotContainsString('eventNoShow', $this->side());
    }

    public function test_appeal_from_the_panel_comes_back_to_the_events_page_and_redraws_its_side_with_the_notice(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/registrations/'.A::id('missed'), 200, self::missed());
        $this->scriptEvent(self::noShow());
        $modal = (string) $this->get('/portal/no-shows/'.A::id('missed').'/appeal?from=session&sessionId='.$this->sessionId)->assertOk()->getContent();
        $this->assertStringContainsString('href="http://localhost/sessions/'.$this->sessionId.'" data-mh-modal-close>Cancel</a>', $modal);
        $this->assertStringContainsString('name="'.NoShowAppealForm::EVENT.'" value="'.$this->sessionId.'"', $modal);
        $this->api->respond('POST', '/api/v1/registrations/'.A::id('missed').'/noShowAppeals', 201, self::appeal());

        $this->call('POST', '/portal/no-shows/'.A::id('missed').'/appeal', ['reason' => 'My car broke down.', 'idempotencyKey' => str_repeat('a', 32), 'from' => 'session', 'sessionId' => $this->sessionId], [], [], InPlace::fromModal(url('/sessions/'.$this->sessionId)))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/sessions/'.$this->sessionId));

        $this->assertSame(['reason' => 'My car broke down.'], $this->api->callsTo('POST', '/api/v1/registrations/'.A::id('missed').'/noShowAppeals')[0]['body']);
        $this->drawAfresh();
        $this->signInAsMember();
        $this->scriptEvent(self::noShow(['appeal' => ['id' => A::id('appeal'), 'etag' => '"r97d42a4ba48fcb2314e5f4fdcc6ccac7"', 'status' => 'pending']]));
        $html = (string) $this->get($this->sessionPage('/sessions/'.$this->sessionId), InPlace::read(ShowSession::YOURS))->assertOk()->getContent();
        $part = InPlace::part($html, ShowSession::YOURS);
        $this->assertStringContainsString('data-testid="eventAppealStatus">Appeal sent</span>', $part);
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.e(NoShowAppealForm::DONE).'</div>', $html, 'The shell draws what was done as the page\'s notice, its words escaped.');
    }

    public function test_an_appeal_that_names_no_event_it_can_go_back_to_comes_back_to_the_registrations(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/registrations/'.A::id('missed').'/noShowAppeals', 201, self::appeal());

        $this->call('POST', '/portal/no-shows/'.A::id('missed').'/appeal', ['reason' => 'My car broke down.', 'idempotencyKey' => str_repeat('b', 32), 'from' => 'session', 'sessionId' => 'https://elsewhere.example'], [], [], InPlace::fromModal(url('/portal/registrations')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/registrations'));
    }

    /**
     * Script readSession's answer: a class that met three days ago, which the member is registered for and
     * may no longer cancel, with their no-show as the server answers it.
     *
     * @param  ?array<string, mixed>  $noShow  `yours.noShow`; null for none.
     */
    private function scriptEvent(?array $noShow): void
    {
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 200, C::session('missedEvent', 'Sample laser class', self::ended(), [
            'priceFor' => 'member',
            'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(0), null),
            'yours' => ['registration' => C::yoursRegistration(A::id('missed'), mayCancel: false, noShow: $noShow), 'mayRegister' => false, 'missing' => null, 'toSign' => [],
                'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false],
        ]));
    }

    /**
     * The member's side of the session's page.
     */
    private function side(): string
    {
        return InPlace::part((string) $this->get($this->sessionPage('/sessions/'.$this->sessionId))->assertOk()->getContent(), ShowSession::YOURS);
    }

    /**
     * A no-show as the server answers it to its person: one that counts, whose appeals close in four
     * days, with no appeal on file.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function noShow(array $fields = []): array
    {
        return ['counts' => true, 'step' => 1, 'acknowledgedAt' => null, 'excusedAt' => null, 'appealUntil' => self::at('+4 days'), 'appeal' => null, ...$fields];
    }

    /**
     * The missed registration as the server answers it to its person, which the modal reads.
     *
     * @return array<string, mixed>
     */
    private static function missed(): array
    {
        return [
            'id' => A::id('missed'),
            'etag' => '"rd151bc60d49ec31104fe6204258ae82b"', 'session' => ['id' => A::id('missedEvent'), 'etag' => '"rac4330aa1f03bffde5d567e53ada9e14"', 'name' => 'Sample laser class'],
            'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => ['amount' => 0, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false, 'sessionStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [],
            'noShow' => self::noShow(), 'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => 'noShow', 'completedAt' => null, 'notCompletedAt' => null,
        ];
    }

    /**
     * The appeal as appealNoShow answers it to its person.
     *
     * @return array<string, mixed>
     */
    private static function appeal(): array
    {
        return [
            'id' => A::id('appeal'),
            'etag' => '"r97d42a4ba48fcb2314e5f4fdcc6ccac7"', 'person' => A::personSummary('signedIn', 'Sample Member'),
            'registration' => ['id' => A::id('missed'), 'etag' => '"rd151bc60d49ec31104fe6204258ae82b"', 'session' => ['id' => A::id('missedEvent'), 'etag' => '"rac4330aa1f03bffde5d567e53ada9e14"', 'name' => 'Sample laser class'], 'endsOn' => self::ended()->format('Y-m-d')],
            'status' => 'pending', 'reason' => 'My car broke down.', 'appealedAt' => A::MOMENT, 'declinedBy' => null, 'declinedAt' => null, 'declineReason' => null,
        ];
    }

    /**
     * A moment some time from now, as the API writes one.
     *
     * @param  string  $relative  How far from now, as PHP reads it.
     */
    private static function at(string $relative): string
    {
        return CarbonImmutable::now('UTC')->modify($relative)->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * When the missed class met: three days ago.
     */
    private static function ended(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->subDays(3)->setTime(18, 0);
    }
}
