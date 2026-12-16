<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\ApiClient\ApiTransport;
use App\Http\Controllers\Hardware\Tablet\ShowTablet;
use App\Http\Controllers\Hardware\Tablet\ShowTabletAgreements;
use App\Http\Controllers\Hardware\Tablet\ShowTabletSession;
use App\Http\Middleware\RespondToModal;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Hardware\HardwareKeys;
use App\Support\Hardware\TabletAnswers;
use App\Support\Hardware\TabletSigning;
use App\Support\Hardware\TabletWords;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;
use Tests\Support\RoutedApiTransport;
use Tests\TestCase;

/**
 * "Sign an agreement" at a check-in tablet (docs/design.md HW-11, HW-12, AGR-5), with the client faked
 * and the clock stopped: the screen of a tablet not pointed at a class, with nothing a touch could follow
 * and nothing of anyone, never stored; its field drawn disabled where the tablet's key may not make a
 * request to sign; a scan that makes the request and opens the signing page with the code kept for it
 * alone; nothing left said as good news and an unknown code refused, with the code in no page or session;
 * the class's way to it, its screen for a pointed tablet with "Back to {class}" sent by itself when idle,
 * and its answer of the tablet's own page once the tablet leaves the class.
 */
final class TabletSignScreenTest extends TestCase
{
    /** A code as a desk scanner types it: a badge's text. */
    private const string CODE = 'MHB1.Wq8Lr2TzKc6Nv4Yb9Jd3Hs5Fx7Gm1Pa0Ue.k3Vt9Rz2Qw6Ly8Nc4Bd1Hf5Xs7Jm0Gq';

    /** The class the tablet is pointed at. */
    private const string CLASS_WORD = 'woodClass';

    /** The API's address of the scan to sign. */
    private const string MAKE = '/api/v1/hardware/current/signatureRequests';

    /** The API, scripted by route. */
    private RoutedApiTransport $api;

    /** The frontend's log. */
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now('UTC')->setTime(17, 50));
        $this->api = new RoutedApiTransport;
        $this->api->fallback('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->app->instance(ApiTransport::class, $this->api);
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $this->withSession([HardwareKeys::SESSION => CheckInTabletTest::kept()]);
    }

    public function test_a_tablet_not_pointed_at_a_class_draws_sign_an_agreement_with_the_scan_and_nothing_a_touch_could_follow_never_stored(): void
    {
        $this->api->fallback('GET', '/api/v1/integrationKeys/current', 200, self::current(null));

        $page = $this->get('/hardware/tablet')->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $page->assertSeeInOrder([TabletWords::SIGN_AN_AGREEMENT, TabletWords::SCAN, TabletWords::SCAN_FIELD, TabletWords::NO_BADGE]);
        CheckInTabletTest::assertKiosk($page);
        $document = self::document($page);
        $this->assertSame(TabletWords::SIGN_AN_AGREEMENT, trim((string) $document->querySelector('[data-testid="tabletTitle"]')?->textContent));
        $status = $document->getElementById(ShowTabletSession::STATUS);
        $this->assertNotNull($status);
        $this->assertSame('30', $status->getAttribute('data-mh-read-again'), 'It reads again every half of the pace the server answered.');
        $this->assertSame('', trim((string) $status->textContent));
        $this->assertStringContainsString(TabletWords::SIGNING_STALE, (string) $document->querySelector('template[data-mh-stale-for="'.ShowTabletSession::STATUS.'"]')?->innerHTML);
        $form = $document->getElementById('scanForm');
        $this->assertNotNull($form);
        $this->assertSame('http://localhost/hardware/tablet/scan', $form->getAttribute('action'));
        $this->assertSame(ShowTablet::ANSWERED, $form->getAttribute('data-mh-target'));
        $field = $document->querySelector('#scanForm input[name="credential"]');
        $this->assertNotNull($field);
        $this->assertSame('', $field->getAttribute('value'));
        $this->assertFalse((bool) $field->hasAttribute('disabled'));
        $this->assertTrue((bool) $document->getElementById('scanPanel')?->hasAttribute('hidden'), 'The camera is drawn hidden, for the script to show.');
        $page->assertSee('/assets/portal/scan.js', false)->assertDontSee('data-testid="tabletBack"', false)->assertDontSee(TabletWords::TYPE);
        $this->assertSame(['GET /api/v1/integrationKeys/current'], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->callsBesideTheOrganization()), 'It reads nothing but itself.');
    }

    public function test_a_tablet_whose_key_may_not_make_a_request_to_sign_draws_the_field_disabled_with_no_camera_and_says_so(): void
    {
        $this->api->fallback('GET', '/api/v1/integrationKeys/current', 200, CheckInTabletTest::current(null));

        $page = $this->get('/hardware/tablet')->assertOk();

        $document = self::document($page);
        $this->assertTrue((bool) $document->querySelector('#scanForm input[name="credential"]')?->hasAttribute('disabled'));
        $this->assertNull($document->getElementById('scanPanel'), 'No camera is opened.');
        $page->assertDontSee('/assets/portal/scan.js', false);
        $this->assertStringContainsString(TabletWords::NO_SIGNATURES, InPlace::part((string) $page->getContent(), ShowTabletSession::STATUS));
    }

    public function test_a_scan_makes_the_request_with_the_code_and_a_key_made_for_it_and_opens_the_signing_page_with_the_code_kept_for_it_alone(): void
    {
        $this->api->fallback('GET', '/api/v1/integrationKeys/current', 200, self::current(null));
        $this->api->respond('POST', self::MAKE, 201, self::made());

        $this->call('POST', '/hardware/tablet/scan', ['credential' => self::CODE], [], [], InPlace::pressed(ShowTablet::ANSWERED, 'http://localhost/hardware/tablet'))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/hardware/sign/'.A::id('request'));

        $call = $this->api->callsTo('POST', self::MAKE)[0];
        $this->assertSame(['credential' => self::CODE], $call['body']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $call['headers']['Idempotency-Key'] ?? '');
        $kept = (array) session(TabletSigning::SESSION);
        $this->assertSame([A::id('request'), CheckInTabletTest::requestSecret()], [$kept['id'] ?? null, $kept['secret'] ?? null]);
        $this->assertSame(['sessionId' => null, 'checkInId' => null], array_intersect_key($kept, ['sessionId' => true, 'checkInId' => true]), 'No class and no check-in: the signing page goes back to the tablet\'s own page.');
    }

    public function test_nothing_left_is_said_as_good_news_and_an_unknown_code_is_refused_and_the_code_is_in_no_page_or_session(): void
    {
        $this->api->fallback('GET', '/api/v1/integrationKeys/current', 200, self::current(null));
        $this->api->respond('POST', self::MAKE, 409, A::refusal('alreadySigned', 'You have signed everything here. Thank you.'));
        $this->api->respond('POST', self::MAKE, 422, A::refusal('credentialNotAccepted', 'This badge or pass can\'t be used here. Ask an admin.'));

        $pages = [];
        $responses = [];
        foreach ([1, 2] as $scan) {
            $pages[] = $this->post('/hardware/tablet/scan', ['credential' => self::CODE])->assertRedirect('/hardware/tablet');
            $pages[] = $page = $this->get('/hardware/tablet')->assertOk();
            $responses[] = InPlace::part((string) $page->getContent(), ShowTabletSession::ANSWER);
        }

        $this->assertStringContainsString('You have signed everything here. Thank you.', $responses[0]);
        $this->assertStringContainsString('alert-success', $responses[0]);
        $this->assertStringContainsString('This badge or pass can\'t be used here. Ask an admin.', html_entity_decode($responses[1], ENT_QUOTES));
        $this->assertStringContainsString('alert-danger', $responses[1]);
        $this->assertSame((string) TabletAnswers::SHOWN_SECONDS, self::document($pages[3])->getElementById(ShowTabletSession::ANSWER)?->getAttribute('data-mh-good-for'));
        foreach ($pages as $page) {
            $this->assertStringNotContainsString(self::CODE, (string) $page->getContent());
        }
        $this->assertStringNotContainsString(self::CODE, serialize($this->app['session.store']->all()));
        $this->assertNull(session(TabletSigning::SESSION));
    }

    public function test_a_class_screen_leads_to_its_sign_an_agreement_which_goes_back_to_the_class_by_itself_after_a_minute(): void
    {
        $this->api->fallback('GET', '/api/v1/integrationKeys/current', 200, self::current(CheckInTabletTest::pointedAt()));
        $this->api->respond('POST', self::MAKE, 201, self::made());

        $class = self::document($this->get(self::classScreen())->assertOk());
        $this->assertStringContainsString(TabletWords::notHereFor('Woodshop basics'), (string) $class->querySelector('[data-testid="tabletNotHere"]')?->textContent);
        $link = $class->querySelector('a[data-testid="tabletAgreements"]');
        $this->assertSame(TabletWords::SIGN_AN_AGREEMENT, trim((string) $link?->textContent));
        $this->assertSame('http://localhost'.self::agreements(), $link?->getAttribute('href'));

        $page = $this->get(self::agreements())->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        CheckInTabletTest::assertKiosk($page);
        $document = self::document($page);
        $this->assertSame(TabletWords::SIGN_AN_AGREEMENT, trim((string) $document->querySelector('[data-testid="tabletTitle"]')?->textContent));
        $this->assertSame('http://localhost'.self::agreements().'/scan', $document->getElementById('scanForm')?->getAttribute('action'));
        $back = $document->querySelector('form[data-testid="tabletBack"]');
        $this->assertNotNull($back);
        $this->assertSame('get', $back->getAttribute('method'));
        $this->assertSame(self::classScreen(), $back->getAttribute('action'));
        $this->assertSame((string) ShowTabletAgreements::IDLE_SECONDS, $back->getAttribute('data-mh-idle-send'));
        $this->assertSame('60', (string) ShowTabletAgreements::IDLE_SECONDS);
        $this->assertSame(TabletWords::backTo('Woodshop basics'), trim((string) $back->textContent));

        $this->post(self::agreements().'/scan', ['credential' => self::CODE])->assertRedirect('/hardware/sign/'.A::id('request'));
        $this->assertSame(A::id(self::CLASS_WORD), ((array) session(TabletSigning::SESSION))['sessionId'] ?? null, 'The signing page goes back to this screen.');
    }

    public function test_once_the_tablet_leaves_the_class_its_sign_an_agreement_and_its_read_again_answer_the_tablets_own_page(): void
    {
        $this->api->respond('GET', '/api/v1/integrationKeys/current', 200, self::current(null));
        $this->api->respond('GET', '/api/v1/integrationKeys/current', 200, self::current(['sessionId' => A::id('otherClass'), 'title' => 'Another class']));
        $this->api->respond('GET', '/api/v1/integrationKeys/current', 200, self::current(CheckInTabletTest::pointedAt()));

        $this->get(self::agreements(), ['MH-Read-Again' => ShowTabletSession::STATUS, 'Accept' => 'text/html'])->assertStatus(303)->assertRedirect('/hardware/tablet');
        $this->get(self::agreements())->assertStatus(303)->assertRedirect('/hardware/tablet');
        $this->get('/hardware/tablet', ['MH-Read-Again' => ShowTabletSession::STATUS, 'Accept' => 'text/html'])->assertStatus(303)->assertRedirect(self::classScreen());
    }

    public function test_the_new_addresses_send_a_browser_with_no_tablets_key_to_set_up_signed_in_or_not_and_call_nothing(): void
    {
        foreach ([[], [SessionSignInStore::GRANT => (new TokenGrant('theTokenOfAPersonSignedIn', 'renewalValue', time() + 600))->toArray()]] as $signedIn) {
            $this->withSession([HardwareKeys::SESSION => null, ...$signedIn]);

            $this->get(self::agreements())->assertRedirect('/hardware/set-up');
            $this->post('/hardware/tablet/scan', ['credential' => self::CODE])->assertRedirect('/hardware/set-up');
            $this->post(self::agreements().'/scan', ['credential' => self::CODE])->assertRedirect('/hardware/set-up');
        }

        $this->assertSame([], $this->api->callsTo('POST', self::MAKE));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/integrationKeys/current'));
    }

    public function test_a_key_the_server_no_longer_takes_on_a_scan_is_forgotten_and_leads_to_set_up(): void
    {
        $this->api->respond('POST', self::MAKE, 401, A::refusal('noCredential', 'This key is not one the system takes.'));

        $this->post('/hardware/tablet/scan', ['credential' => self::CODE])->assertRedirect('/hardware/set-up');

        $this->assertNull(session(HardwareKeys::SESSION));
    }

    public function test_the_code_scanned_is_in_no_log_line_header_or_address_whatever_the_answer(): void
    {
        $this->api->fallback('GET', '/api/v1/integrationKeys/current', 200, self::current(null));
        $this->api->respond('POST', self::MAKE, 201, self::made());
        $this->api->respond('POST', self::MAKE, 422, A::refusal('credentialNotAccepted', 'This badge or pass can\'t be used here. Ask an admin.'));
        $this->api->respond('POST', self::MAKE, 500, A::refusal('unexpected', 'The member system failed.'));

        $responses = [];
        foreach ([1, 2, 3] as $scan) {
            $responses[] = $this->post('/hardware/tablet/scan', ['credential' => self::CODE]);
            $responses[] = $this->get('/hardware/tablet');
        }

        $this->assertNotSame([], $this->log->entries(), 'The refusals were logged, so the log is searched.');
        foreach ($responses as $response) {
            $this->assertStringNotContainsString(self::CODE, (string) $response->headers);
            $this->assertStringNotContainsString(self::CODE, (string) $response->getContent());
        }
        foreach ($this->log->entries() as $entry) {
            $this->assertStringNotContainsString(self::CODE, $entry['message'].print_r($entry['context'], true));
        }
        foreach ($this->api->callsTo('POST', self::MAKE) as $call) {
            $this->assertSame(self::MAKE, $call['path'], 'The code is in the body alone, never the address.');
            $this->assertSame([], $call['query']);
        }
    }

    /**
     * The tablet's read of itself, its key holding the permission to make a request to sign.
     *
     * @param  ?array<string, mixed>  $pointedAt  The class it is pointed at; null for none.
     * @return array<string, mixed>
     */
    public static function current(?array $pointedAt): array
    {
        return ['etag' => '"r515c590feef518563ec7d0db57422419"', 'grantedPermissions' => ['events.checkInSignatureRequest.create', 'events.checkInTablet.create', 'events.checkInTablet.delete', 'events.checkInTablet.view', 'events.checkIn.create', 'events.registrationSearch.view', 'events.signatureRequest.create'], ...array_diff_key(CheckInTabletTest::current($pointedAt), ['grantedPermissions' => true])];
    }

    /**
     * A request made by a scan to sign, as making it answers.
     *
     * @return array<string, mixed>
     */
    public static function made(): array
    {
        return ['etag' => '"r90bfb829b2bb20d30623ef06e744a3ea"', ...CheckInTabletTest::madeRequest(), 'checkInId' => null, 'place' => ['toSign' => [['documentId' => A::id('liability'), 'title' => 'Liability agreement', 'stillToSign' => ['person'], 'signers' => ['person']]]]];
    }

    /**
     * The class's screen.
     */
    private static function classScreen(): string
    {
        return 'http://localhost/hardware/tablet/'.A::id(self::CLASS_WORD);
    }

    /**
     * The class's "Sign an agreement".
     */
    private static function agreements(): string
    {
        return '/hardware/tablet/'.A::id(self::CLASS_WORD).'/agreements';
    }

    /**
     * A page as a document.
     *
     * @param  TestResponse<Response>  $page  The page.
     */
    private static function document(TestResponse $page): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
    }
}
