<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Home\ShowHome;
use App\Http\Controllers\Portal\NoShows\NoShowAppealForm;
use App\Http\Controllers\Portal\Registrations\ShowRegistrations;
use App\Http\Middleware\RespondToModal;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * Appeal in the portal (docs/design.md EVT-22), with the client faked: offered beside the home's warning
 * for a missed class and under a past no-show in the person's registrations while its last day has not
 * passed and no appeal of it is on file, and the appeal's status in its place once one is; its modal,
 * which says the class and its day and sends the reason with its own key, then closes into the parts that
 * show the no-show, redrawn, with the notice; a refusal drawn in the modal in the server's words, the key
 * given back after an answer whose outcome is not known; and a guardian's appeal of their child's no-show.
 */
final class NoShowAppealTest extends PortalTestCase
{
    /** The person stands on no waiting list, and has nothing coming up, unless a test says otherwise. */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([]));
    }

    public function test_the_home_offers_appeal_beside_the_warning_in_time_and_with_no_appeal_on_file(): void
    {
        $this->signInWithWarning();
        $this->api->respond('GET', $this->registrationPath(), 200, self::missed());

        $part = InPlace::part((string) $this->get('/portal')->assertOk()->getContent(), ShowHome::TO_FINISH);

        $this->assertStringContainsString('Acknowledge</button>', $part);
        $this->assertStringContainsString('href="http://localhost/portal/no-shows/'.A::id('missed').'/appeal?from=home" data-mh-modal="" data-mh-target="'.ShowHome::TO_FINISH.'" data-testid="noShowAppeal">Appeal</a>', $part);
    }

    public function test_the_home_reads_the_appeals_status_once_one_is_on_file_and_offers_nothing_once_the_day_passed(): void
    {
        $this->signInWithWarning();
        $this->api->respond('GET', $this->registrationPath(), 200, self::missed(['appeal' => ['id' => A::id('appeal'), 'etag' => '"ra269504529a821c3ffbeefa9521ccbfc"', 'status' => 'pending']]));
        $part = InPlace::part((string) $this->get('/portal')->assertOk()->getContent(), ShowHome::TO_FINISH);
        $this->assertStringContainsString('data-testid="noShowAppealStatus">Appeal sent</p>', $part);
        $this->assertStringNotContainsString('data-testid="noShowAppeal"', $part);

        $this->drawAfresh();
        $this->signInWithWarning();
        $this->api->respond('GET', $this->registrationPath(), 200, self::missed(['appealUntil' => self::at('-1 hour')]));
        $part = InPlace::part((string) $this->get('/portal')->assertOk()->getContent(), ShowHome::TO_FINISH);
        $this->assertStringNotContainsString('data-testid="noShowAppeal', $part);
        $this->assertStringContainsString('Acknowledge</button>', $part);
    }

    public function test_the_registrations_offer_appeal_under_a_no_show_in_time_and_its_status_once_decided(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
            self::missed([], 'open', 'An open class'),
            self::missed(['appeal' => ['id' => A::id('granted'), 'etag' => '"re39332eeb0927592afd1e795338a2b61"', 'status' => 'granted']], 'granted', 'A granted class'),
            self::missed(['appeal' => ['id' => A::id('declined'), 'etag' => '"r192cb26ca19a06e8867cdcc502b1d5b7"', 'status' => 'declined']], 'declined', 'A declined class'),
            self::missed(['appealUntil' => self::at('-1 hour')], 'late', 'A late class'),
        ]));

        $part = InPlace::part((string) $this->get('/portal/registrations')->assertOk()->getContent(), ShowRegistrations::EARLIER);

        $this->assertSame(1, substr_count($part, '>Appeal</a>'), 'Only the no-show in time with no appeal offers Appeal.');
        $this->assertStringContainsString('href="http://localhost/portal/no-shows/'.A::id('open').'/appeal" data-mh-modal="" data-mh-target="'.ShowRegistrations::EARLIER.'" data-testid="earlierAppeal">Appeal</a>', $part);
        $this->assertStringContainsString('data-testid="earlierAppealStatus">Appeal granted</span>', $part);
        $this->assertStringContainsString('data-testid="earlierAppealStatus">Appeal declined</span>', $part);
    }

    public function test_the_modal_sends_the_reason_with_its_key_and_closes_into_to_finish_redrawn_with_the_notice(): void
    {
        $this->signInAsMember();
        $this->scriptModal();
        $modal = (string) $this->get('/portal/no-shows/'.A::id('missed').'/appeal?from=home')->assertOk()->getContent();
        $this->assertStringContainsString('Sample laser class, '.self::ended()->format('l, F j'), $modal);
        $this->assertStringContainsString('<label class="form-label required" for="noShowAppeal-reason">Reason</label>', $modal);
        $this->assertStringContainsString('>Send appeal</button>', $modal);
        $this->assertStringContainsString('href="http://localhost/portal" data-mh-modal-close>Cancel</a>', $modal);
        $this->api->respond('POST', $this->registrationPath().'/noShowAppeals', 201, self::appeal());

        $this->call('POST', '/portal/no-shows/'.A::id('missed').'/appeal', ['reason' => 'My car broke down.', 'idempotencyKey' => str_repeat('a', 32), 'from' => 'home'], [], [], InPlace::fromModal(url('/portal')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal'));

        $sent = $this->api->callsTo('POST', $this->registrationPath().'/noShowAppeals')[0];
        $this->assertSame(['reason' => 'My car broke down.'], $sent['body']);
        $this->assertSame(str_repeat('a', 32), $sent['headers']['Idempotency-Key'] ?? null);
        $this->drawAfresh();
        $this->signInWithWarning();
        $this->api->respond('GET', $this->registrationPath(), 200, self::missed(['appeal' => ['id' => A::id('appeal'), 'etag' => '"ra269504529a821c3ffbeefa9521ccbfc"', 'status' => 'pending']]));
        $html = (string) $this->get('/portal', InPlace::read(ShowHome::TO_FINISH))->assertOk()->getContent();
        $this->assertStringContainsString('Appeal sent', InPlace::part($html, ShowHome::TO_FINISH));
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.e(NoShowAppealForm::DONE).'</div>', $html);
    }

    public function test_a_refusal_is_drawn_in_the_modal_in_the_servers_words_and_an_unsure_one_gives_the_key_back(): void
    {
        $this->signInAsMember();
        $path = $this->registrationPath().'/noShowAppeals';
        $this->api->respond('POST', $path, 409, A::refusal('appealClosed', 'You can\'t appeal this no-show any more. The last day was Friday, December 18.'));
        $this->api->respond('POST', $path, 503, A::refusal('unavailable', 'This is not working just now. Try again in a minute.'));
        $modal = '/portal/no-shows/'.A::id('missed').'/appeal';

        $this->call('POST', $modal, ['reason' => 'My car broke down.', 'idempotencyKey' => str_repeat('b', 32)], [], [], InPlace::fromModal(url('/portal/registrations')))->assertRedirect(url($modal));
        $this->scriptModal();
        $html = (string) $this->get($modal)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-mh-modal-refusal.*?You can&\#039;t appeal this no-show any more\. The last day was Friday, December 18\.#s', $html);
        $this->assertStringContainsString('>My car broke down.</textarea>', $html);

        $this->call('POST', $modal, ['reason' => 'My car broke down.', 'idempotencyKey' => str_repeat('c', 32)], [], [], InPlace::fromModal(url('/portal/registrations')))->assertRedirect(url($modal));
        $this->scriptModal();
        $this->get($modal)->assertOk()->assertSee('name="idempotencyKey" value="'.str_repeat('c', 32).'"', false);
    }

    public function test_a_guardian_appeals_their_childs_no_show_and_comes_back_to_their_registrations(): void
    {
        $this->signInAsMember(['guardianOf' => [['id' => A::id('child'), 'etag' => '"r85f75dd29e8c4b71b985492fc0cefc2b"', 'name' => 'Sample Child']]]);
        $childs = '/api/v1/registrations/'.A::id('childMissed');
        $this->api->respond('GET', $childs, 200, self::missed([], 'childMissed', 'A class for children', 'child', 'Sample Child'));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('childMissedEvent'), 200, C::given(C::session('childMissedEvent', 'A class for children', self::ended())));
        $this->get('/portal/no-shows/'.A::id('childMissed').'/appeal')->assertOk()->assertSee('A class for children')->assertSee('href="http://localhost/portal/registrations" data-mh-modal-close>Cancel</a>', false);
        $this->api->respond('POST', $childs.'/noShowAppeals', 201, self::appeal());

        $this->call('POST', '/portal/no-shows/'.A::id('childMissed').'/appeal', ['reason' => 'They were sick.', 'idempotencyKey' => str_repeat('d', 32)], [], [], InPlace::fromModal(url('/portal/registrations')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/registrations'));

        $this->assertSame(['reason' => 'They were sick.'], $this->api->callsTo('POST', $childs.'/noShowAppeals')[0]['body']);
    }

    /**
     * Sign the member in with a warning for the missed class on their record.
     */
    private function signInWithWarning(): void
    {
        $this->signInAsMember(['noShowWarning' => ['registrationId' => A::id('missed'), 'session' => ['id' => A::id('missedEvent'), 'etag' => '"r8c06265b617a4e7c26a6a9dca9ceb9a6"', 'name' => 'Sample laser class'], 'endsOn' => self::ended()->format('Y-m-d')]]);
    }

    /**
     * Script what the modal reads: the missed registration and its class.
     */
    private function scriptModal(): void
    {
        $this->api->respond('GET', $this->registrationPath(), 200, self::missed());
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('missedEvent'), 200, C::given(C::session('missedEvent', 'Sample laser class', self::ended())));
    }

    /**
     * The missed registration at the API.
     */
    private function registrationPath(): string
    {
        return '/api/v1/registrations/'.A::id('missed');
    }

    /**
     * A moment some time from now, as the API writes one.
     *
     * @param  string  $relative  How far from now, as PHP reads it.
     */
    private static function at(string $relative): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify($relative)->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * When the missed class met: three days ago.
     */
    private static function ended(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-3 days')->setTime(18, 0);
    }

    /**
     * A missed registration as the server answers it to its person: a no-show that counts, whose appeals
     * close in four days, with no appeal on file.
     *
     * @param  array<string, mixed>  $noShow  Fields of its no-show in place of the defaults.
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its class's title.
     * @param  string  $person  The word the id of the person registered is made from.
     * @param  string  $name  Their name.
     * @return array<string, mixed>
     */
    private static function missed(array $noShow = [], string $word = 'missed', string $title = 'Sample laser class', string $person = 'signedIn', string $name = 'Sample Member'): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r85c946dbc9e89d90f3c2d0dfab9f9d6c"', 'session' => ['id' => A::id($word.'Event'), 'etag' => '"r08de66634352dafc00057568ddf4910e"', 'name' => $title],
            'person' => A::personSummary($person, $name), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => ['amount' => 0, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false, 'sessionStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [],
            'noShow' => ['counts' => true, 'step' => 1, 'acknowledgedAt' => null, 'excusedAt' => null, 'appealUntil' => self::at('+4 days'), 'appeal' => null, ...$noShow],
            'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => 'noShow', 'completedAt' => null, 'notCompletedAt' => null,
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
            'etag' => '"ra269504529a821c3ffbeefa9521ccbfc"', 'person' => A::personSummary('signedIn', 'Sample Member'),
            'registration' => ['id' => A::id('missed'), 'etag' => '"r4511225180027d482ec12dbb4888afa8"', 'session' => ['id' => A::id('missedEvent'), 'etag' => '"r8c06265b617a4e7c26a6a9dca9ceb9a6"', 'name' => 'Sample laser class'], 'endsOn' => self::ended()->format('Y-m-d')],
            'status' => 'pending', 'reason' => 'My car broke down.', 'appealedAt' => A::MOMENT, 'declinedBy' => null, 'declinedAt' => null, 'declineReason' => null,
        ];
    }
}
