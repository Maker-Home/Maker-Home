<?php

declare(strict_types=1);

namespace Tests\Feature\Links;

use App\Http\Controllers\Public\NoShowAppeals\ShowNoShowAppealLink;
use App\Services\Links\LinkTokens;
use Illuminate\Contracts\Session\Session;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\PricingLevelAnswers;

/**
 * The pages the link in a no-show's notice opens (docs/design.md EVT-22, SEC-32), with the client faked:
 * the landing exchanges the secret and goes on to an address with none; the page shows the class, its day
 * and the last day to appeal, and nothing else of the person or the registration, and asks the reason;
 * Send appeal sends it with the link's token and the form's key, and the page then says it was sent; a
 * refusal is shown in its words with the reason kept; and a link that no longer stands, or a Send answered
 * 401 because an earlier Send spent the link, leads to the page that says it can't be used any more.
 */
final class NoShowAppealLinkTest extends PortalTestCase
{
    private const string LINK_SECRET = 'aNoShowAppealLinkSecretOfAtLeastOneHundredTwentyEightBits';

    private const string LINK_TOKEN = 'theNoShowAppealLinksOwnTokenGivenOnce';

    /** The words of the page that says the link can't be used. */
    private const string NOT_WORKING = 'This link can\'t be used any more. If you already sent an appeal, you\'ll be told when it is decided. You can also sign in to see it.';

    private string $registrationId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->registrationId = A::id('missed');
    }

    public function test_the_landing_exchanges_the_secret_and_goes_on_to_an_address_without_it(): void
    {
        $this->api->respond('POST', '/api/v1/linkSessions', 201, $this->exchanged());

        $this->get('/no-show-appeals/open?secret='.self::LINK_SECRET)->assertStatus(303)->assertRedirect('/no-show-appeals/'.$this->registrationId)->assertHeader('Referrer-Policy', 'no-referrer');

        $session = (string) json_encode($this->app->make(Session::class)->all());
        $this->assertStringContainsString(self::LINK_TOKEN, $session);
        $this->assertStringNotContainsString(self::LINK_SECRET, $session, 'The secret is kept nowhere.');
        $this->assertSame([], $this->api->callsTo('POST', $this->appeals()), 'Opening the link appeals nothing.');
    }

    public function test_a_server_that_is_down_at_the_landing_is_drawn_in_its_words_and_one_that_ends_the_link_says_it_cannot_be_used(): void
    {
        $this->api->respond('POST', '/api/v1/linkSessions', 503, A::refusal('unavailable', 'This is not working just now. Try again in a minute.'));
        $this->api->respond('POST', '/api/v1/linkSessions', 401, A::refusal('linkRefused', 'This link does not work. It may have expired or already been used.'));

        $this->get('/no-show-appeals/open?secret='.self::LINK_SECRET)->assertOk()->assertSeeText('This is not working just now. Try again in a minute.')->assertDontSeeText('can\'t be used');
        $this->get('/no-show-appeals/open?secret='.self::LINK_SECRET)->assertOk()->assertSee('data-testid="noShowAppealLinkNotWorking"', false)->assertSeeText(self::NOT_WORKING);
    }

    public function test_a_server_that_is_down_on_the_page_is_drawn_in_its_words_and_the_token_is_kept(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/registrations/'.$this->registrationId, 503, A::refusal('unavailable', 'This is not working just now. Try again in a minute.'));

        $this->get('/no-show-appeals/'.$this->registrationId)->assertOk()->assertSeeText('This is not working just now. Try again in a minute.')->assertDontSeeText('can\'t be used');

        $this->assertNotNull(session(LinkTokens::SESSION.'.noShowAppeal '.$this->registrationId), 'The link\'s token is kept.');
    }

    public function test_a_link_of_another_type_is_said_at_its_address_that_it_cannot_be_used(): void
    {
        $this->api->respond('POST', '/api/v1/linkSessions', 201, $this->exchanged('manageRegistration'));

        $this->get('/no-show-appeals/open?secret='.self::LINK_SECRET)->assertOk()->assertSee('data-testid="noShowAppealLinkNotWorking"', false);
        $this->get('/no-show-appeals/open')->assertOk()->assertSee('data-testid="noShowAppealLinkNotWorking"', false);
    }

    public function test_the_page_of_a_link_that_stands_shows_the_class_its_day_and_the_last_day_and_nothing_else(): void
    {
        $this->holdToken();
        $this->scriptPage();

        $page = $this->get('/no-show-appeals/'.$this->registrationId)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $page->assertSeeText('Sample laser class')->assertSeeText(self::ended()->format('l, F j'))
            ->assertSeeText('Last day to appeal')->assertSeeText((new \DateTimeImmutable('+3 days', new \DateTimeZone('UTC')))->format('l, F j'))
            ->assertSee('for="noShowAppealLink-reason">Reason</label>', false)->assertSee('data-testid="noShowAppealLinkSend">Send appeal</button>', false);
        $page->assertDontSee('Sample Member')->assertDontSee('25.00');
    }

    public function test_send_appeal_sends_the_reason_with_its_key_and_the_page_then_says_it_was_sent(): void
    {
        $this->holdToken();
        $this->api->respond('POST', $this->appeals(), 201, self::appeal());

        $this->post('/no-show-appeals/'.$this->registrationId, ['reason' => 'My car broke down.', 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect('/no-show-appeals/'.$this->registrationId);

        $sent = $this->api->callsTo('POST', $this->appeals())[0];
        $this->assertSame(['reason' => 'My car broke down.'], $sent['body']);
        $this->assertSame(str_repeat('a', 32), $sent['headers']['Idempotency-Key'] ?? null);
        $this->assertNull(session(LinkTokens::SESSION.'.noShowAppeal '.$this->registrationId), 'The link\'s token is forgotten once the appeal is sent.');
        $this->get('/no-show-appeals/'.$this->registrationId)->assertOk()->assertSeeText(ShowNoShowAppealLink::SENT_WORDS)->assertDontSee('Send appeal');
    }

    public function test_a_refusal_is_shown_on_the_page_in_its_words_with_the_reason_kept(): void
    {
        $this->holdToken();
        $this->api->respond('POST', $this->appeals(), 503, A::refusal('unavailable', 'This is not working just now. Try again in a minute.'));

        $this->post('/no-show-appeals/'.$this->registrationId, ['reason' => 'My car broke down.', 'idempotencyKey' => str_repeat('b', 32)])->assertRedirect('/no-show-appeals/'.$this->registrationId);

        $this->scriptPage();
        $this->get('/no-show-appeals/'.$this->registrationId)->assertOk()->assertSeeText('This is not working just now. Try again in a minute.')
            ->assertSee('>My car broke down.</textarea>', false)->assertSee('name="idempotencyKey" value="'.str_repeat('b', 32).'"', false);
        $this->assertNotNull(session(LinkTokens::SESSION.'.noShowAppeal '.$this->registrationId), 'The link\'s token is kept after a refusal that does not end it.');
    }

    public function test_a_link_that_no_longer_stands_is_said_so_on_its_page_with_a_way_to_sign_in(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/registrations/'.$this->registrationId, 401, A::refusal('noCredential', 'Sign in first.'));

        $this->get('/no-show-appeals/'.$this->registrationId)->assertOk()->assertSee('data-testid="noShowAppealLinkNotWorking"', false)->assertSeeText(self::NOT_WORKING)->assertSee('href="http://localhost/sign-in?returnTo=%2Fportal%2Fregistrations"', false);

        $this->holdToken();
        $this->scriptPage(['appeal' => ['id' => A::id('appeal'), 'etag' => '"r070c15b6482b087293be7c835c873ea2"', 'status' => 'pending']]);
        $this->get('/no-show-appeals/'.$this->registrationId)->assertOk()->assertSee('data-testid="noShowAppealLinkNotWorking"', false);
    }

    public function test_a_send_answered_401_after_an_earlier_send_spent_the_link_is_drawn_as_the_page_that_says_so(): void
    {
        $this->holdToken();
        $this->api->respond('POST', $this->appeals(), 401, A::refusal('noCredential', 'Sign in first.'));

        $this->post('/no-show-appeals/'.$this->registrationId, ['reason' => 'My car broke down.', 'idempotencyKey' => str_repeat('c', 32)])->assertRedirect('/no-show-appeals/'.$this->registrationId);

        $this->get('/no-show-appeals/'.$this->registrationId)->assertOk()->assertSee('data-testid="noShowAppealLinkNotWorking"', false)->assertSeeText(self::NOT_WORKING)->assertDontSee('Sign in first.');
        $this->assertNull(session(LinkTokens::SESSION.'.noShowAppeal '.$this->registrationId));
    }

    public function test_a_send_refused_at_the_records_is_drawn_as_the_page_that_says_the_link_cannot_be_used(): void
    {
        $this->holdToken();
        $this->api->respond('POST', $this->appeals(), 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'events.noShowAppeal.create'));

        $this->post('/no-show-appeals/'.$this->registrationId, ['reason' => 'My car broke down.', 'idempotencyKey' => str_repeat('c', 32)])->assertRedirect('/no-show-appeals/'.$this->registrationId);
        $this->get('/no-show-appeals/'.$this->registrationId)->assertOk()->assertSee('data-testid="noShowAppealLinkNotWorking"', false);

        $this->assertNull(session(LinkTokens::SESSION.'.noShowAppeal '.$this->registrationId));
    }

    /**
     * The appeals of the registration at the API.
     */
    private function appeals(): string
    {
        return '/api/v1/registrations/'.$this->registrationId.'/noShowAppeals';
    }

    /**
     * Script what the page reads: the registration with the link's token, and its class.
     *
     * @param  array<string, mixed>  $noShow  Fields of its no-show in place of the defaults.
     */
    private function scriptPage(array $noShow = []): void
    {
        $this->api->respond('GET', '/api/v1/registrations/'.$this->registrationId, 200, [
            'id' => $this->registrationId,
            'etag' => '"r5e0c667e0efc4c2a33df76be87374593"', 'session' => ['id' => A::id('missedEvent'), 'etag' => '"rcde5bc0f7b1e2882c06348cb7a29b579"', 'name' => 'Sample laser class'],
            'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => ['amount' => 2500, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false, 'sessionStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [],
            'noShow' => ['counts' => true, 'step' => 1, 'acknowledgedAt' => null, 'excusedAt' => null, 'appealUntil' => (new \DateTimeImmutable('+4 days', new \DateTimeZone('UTC')))->setTime(0, 0)->format('Y-m-d\TH:i:s\Z'), 'appeal' => null, ...$noShow],
            'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => 'noShow', 'completedAt' => null, 'notCompletedAt' => null,
        ]);
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('missedEvent'), 200, C::given(C::session('missedEvent', 'Sample laser class', self::ended())));
    }

    /**
     * When the missed class met: three days ago.
     */
    private static function ended(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-3 days')->setTime(18, 0);
    }

    /**
     * The appeal as appealNoShow answers it.
     *
     * @return array<string, mixed>
     */
    private static function appeal(): array
    {
        return [
            'id' => A::id('appeal'),
            'etag' => '"r070c15b6482b087293be7c835c873ea2"', 'person' => A::personSummary('signedIn', 'Sample Member'),
            'registration' => ['id' => A::id('missed'), 'etag' => '"r655426dd4c0cc389d880ecd084341554"', 'session' => ['id' => A::id('missedEvent'), 'etag' => '"rcde5bc0f7b1e2882c06348cb7a29b579"', 'name' => 'Sample laser class'], 'endsOn' => self::ended()->format('Y-m-d')],
            'status' => 'pending', 'reason' => 'My car broke down.', 'appealedAt' => A::MOMENT, 'declinedBy' => null, 'declinedAt' => null, 'declineReason' => null,
        ];
    }

    /**
     * What the exchange answers.
     *
     * @param  string  $type  The link's type.
     * @return array<string, mixed>
     */
    private function exchanged(string $type = 'noShowAppeal'): array
    {
        return ['token' => self::LINK_TOKEN, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'type' => $type, 'recordId' => $this->registrationId];
    }

    /**
     * Keep the link's token in this browser's session, as the landing does.
     */
    private function holdToken(): void
    {
        $this->withSession([LinkTokens::SESSION => ['noShowAppeal '.$this->registrationId => ['token' => self::LINK_TOKEN, 'type' => 'noShowAppeal', 'recordId' => $this->registrationId, 'expiresAt' => time() + 900]]]);
    }
}
