<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Http\Controllers\Hardware\Tablet\ShowTabletSession;
use App\Http\Controllers\Hardware\Tablet\TabletSigningPlace;
use App\Http\Controllers\Public\Signing\SigningCodes;
use App\Http\Controllers\Public\Signing\SignSignatureRequest;
use App\Support\Hardware\HardwareKeys;
use App\Support\Hardware\TabletSigning;
use App\Support\Hardware\TabletWords;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Signing\SigningTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\VersionPdfs;

/**
 * A document signed at a check-in tablet (docs/design.md HW-11, AGR-6, AGR-8), with the client faked and
 * the clock stopped: the frontend's one signing page in the tablet's frame, read with the code the
 * tablet keeps for that request alone, with nothing a touch could follow; a person under 18's two parts
 * drawn from `signers`; the last part signed goes back to check-in, which says the person is checked in,
 * and forgets the code; Cancel forgets it; a minute without a press or a read of the page while shown
 * forgets it and the page goes back; a mark that the page was hidden keeps it ten minutes from the first
 * mark of that stretch and no longer; nothing outlives the request; and the phone's page does not take
 * the tablet's code.
 */
final class TabletSigningTest extends SigningTestCase
{
    /** The class the tablet is pointed at. */
    private const string CLASS_WORD = 'woodClass';

    /** Now. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(17, 50);
        $this->travelTo($this->now);
        $this->withSession([HardwareKeys::SESSION => CheckInTabletTest::kept(), TabletSigning::SESSION => $this->code()]);
        $this->api->fallback('GET', '/api/v1/integrationKeys/current', 200, CheckInTabletTest::current(CheckInTabletTest::pointedAt()));
    }

    public function test_the_signing_page_is_drawn_in_the_tablets_frame_read_with_its_code_with_cancel_and_nothing_a_touch_could_follow(): void
    {
        $this->scriptRequest('open');

        $page = $this->get(self::page())->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $page->assertSeeInOrder(['Sample agreement', 'For Sample Person · Sample class', 'First paragraph of the agreement.', '>Sign</button>', TabletWords::CANCEL, TabletWords::GOES_BACK], false);
        CheckInTabletTest::assertKiosk($page);
        $document = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
        $this->assertSame(self::page().'/signature', $document->querySelector('form[data-testid="signingForm"]')?->getAttribute('action'));
        $cancel = $document->querySelector('form[data-testid="tabletSigningCancel"]');
        $this->assertNotNull($cancel);
        $this->assertSame(self::page(), $cancel->getAttribute('action'));
        $this->assertTrue($cancel->hasAttribute('data-mh-page'));
        $this->assertSame('DELETE', $cancel->querySelector('input[name="_method"]')?->getAttribute('value'));
        $this->assertSame((string) TabletSigningPlace::READ_AGAIN_SECONDS, $document->getElementById(TabletSigningPlace::WAIT)?->getAttribute('data-mh-read-again'));
        $this->assertSame(['secret' => self::SECRET], $this->api->callsTo('GET', '/api/v1/signatureRequests/'.$this->requestId)[0]['query']);
    }

    public function test_a_link_in_the_documents_text_is_drawn_as_its_text_alone_at_the_tablet_and_as_a_link_on_the_phone(): void
    {
        $agreement = ['documentId' => 'agr5ba32', 'versionNumber' => 2, 'title' => 'Sample agreement', 'body' => "Read the [shop rules](https://example.org/rules) first.\n", 'bodyFormat' => 'marks', 'pdf' => null, 'files' => []];
        $this->scriptRequest('open', 'person', ['agreement' => $agreement]);

        $tablet = $this->get(self::page())->assertOk();
        $this->withSession([SigningCodes::SESSION => [$this->requestId => ['secret' => self::SECRET, 'expiresAt' => $this->now->getTimestamp() + 600]]]);
        $phone = (string) $this->get('/sign/'.$this->requestId)->assertOk()->getContent();

        CheckInTabletTest::assertKiosk($tablet);
        $this->assertMatchesRegularExpression('/Read the\s+shop rules\s+first\./', (string) HTMLDocument::createFromString((string) $tablet->getContent(), LIBXML_NOERROR)->querySelector('[data-testid="signingText"]')?->textContent);
        $this->assertStringNotContainsString('https://example.org/rules', (string) $tablet->getContent(), 'No address of the link is on the tablet.');
        $this->assertStringContainsString('<a href="https://example.org/rules" rel="noopener noreferrer">shop rules</a>', $phone, 'The person\'s own page draws the link as before.');
    }

    public function test_a_version_given_as_a_pdf_is_drawn_at_the_tablet_with_its_link_though_the_texts_links_are_not(): void
    {
        $this->scriptRequest('open', 'person', ['agreement' => ['documentId' => A::id('pelican'), 'versionNumber' => 2, 'title' => 'Pelican release', ...VersionPdfs::fields(), 'files' => []]]);

        $page = $this->get(self::page())->assertOk();
        $html = (string) $page->getContent();

        VersionPdfs::assertDrawn($html, A::id('pelican'), 2, 'Pelican release');
        CheckInTabletTest::assertKiosk($page, ['/documents/'.A::id('pelican').'/versions/2/pdf']);
        $this->assertGreaterThan(strpos($html, 'data-testid="openVersionPdf"'), strpos($html, 'data-testid="signingForm"'), 'The form stands under the link.');
    }

    public function test_the_signing_page_sends_cancel_by_itself_after_a_minute_with_nothing_typed_or_pressed_or_ten_minutes_hidden(): void
    {
        $this->scriptRequest('open');

        $document = HTMLDocument::createFromString((string) $this->get(self::page())->assertOk()->getContent(), LIBXML_NOERROR);
        $cancel = $document->querySelector('form[data-testid="tabletSigningCancel"]');
        $this->assertNotNull($cancel);

        $this->assertSame('60', $cancel->getAttribute('data-mh-idle-send'), 'Cancel is sent after sixty seconds with nothing typed or pressed while the page is shown.');
        $this->assertSame('600', $cancel->getAttribute('data-mh-idle-hidden'), 'Cancel is sent once the page has been hidden ten minutes in one stretch.');
        $this->assertSame([60, 600], [TabletSigningPlace::IDLE_SECONDS, TabletSigningPlace::HIDDEN_SECONDS]);
        $this->assertSame(self::page().'/hidden', $cancel->getAttribute('data-mh-idle-hidden-mark'), 'The page says where it marks itself hidden.');
        $this->assertLessThan(TabletSigning::WAIT_SECONDS, TabletSigningPlace::READ_AGAIN_SECONDS, 'The page reads itself more often than the code lives.');
    }

    public function test_a_read_of_the_page_while_shown_keeps_the_code_a_minute_from_the_read_and_a_plain_load_does_not(): void
    {
        $this->scriptRequest('open');

        $this->at(50);
        $this->read()->assertOk();
        $this->at(100);
        $this->assertTrue($this->live(), 'A code read at 50 seconds is live at 100.');
        $this->at(110);
        $this->assertFalse($this->live(), 'It is gone a minute after the read, the plain loads keeping nothing.');
    }

    public function test_a_code_never_read_is_gone_a_minute_after_it_was_made(): void
    {
        $this->scriptRequest('open');

        $this->at(59);
        $this->assertTrue($this->live());
        $this->at(60);
        $this->assertFalse($this->live());
    }

    public function test_a_hidden_mark_keeps_the_code_ten_minutes_from_the_first_mark_of_the_stretch_and_no_longer(): void
    {
        $this->withSession([TabletSigning::SESSION => $this->code(3600)]);
        $this->scriptRequest('open');

        $this->at(30);
        $this->mark()->assertNoContent();
        $this->at(600);
        $this->mark()->assertNoContent();
        $this->at(629);
        $this->assertTrue($this->live(), 'A mark at 30 seconds keeps the code to 630.');
        $this->at(630);
        $this->assertFalse($this->live(), 'A second mark of the same stretch moves nothing.');
    }

    public function test_a_read_after_a_hidden_mark_returns_the_code_to_a_minute_from_the_read(): void
    {
        $this->withSession([TabletSigning::SESSION => $this->code(3600)]);
        $this->scriptRequest('open');

        $this->at(30);
        $this->mark()->assertNoContent();
        $this->at(40);
        $this->read()->assertOk();
        $this->assertSame($this->now->getTimestamp() + 100, $this->until());
        $this->mark()->assertNoContent();
        $this->assertSame($this->now->getTimestamp() + 640, $this->until(), 'The read ended the stretch, so the next mark starts another.');
        $this->at(100);
        $this->read()->assertOk();
        $this->at(160);
        $this->assertFalse($this->live());
    }

    public function test_a_mark_or_a_read_keeps_nothing_for_a_code_run_out_another_request_or_a_browser_without_the_tablets_key(): void
    {
        $this->scriptRequest('open');
        $other = A::id('otherRequest');

        $this->at(30);
        $this->post('/hardware/sign/'.$other.'/hidden')->assertNoContent();
        $this->get('/hardware/sign/'.$other, ['MH-Read-Again' => TabletSigningPlace::WAIT, 'Accept' => 'text/html'])->assertRedirect('/hardware/tablet');
        $this->withSession([HardwareKeys::SESSION => null]);
        $this->mark()->assertNoContent();
        $this->read()->assertRedirect('/hardware/set-up');
        $this->withSession([HardwareKeys::SESSION => CheckInTabletTest::kept()]);
        $this->assertSame($this->now->getTimestamp() + TabletSigning::WAIT_SECONDS, $this->until(), 'Nothing kept the code longer.');

        $this->at(60);
        $this->mark()->assertNoContent();
        $this->read()->assertRedirect('/hardware/tablet');
        $this->at(61);
        $this->assertFalse($this->live(), 'A code that ran out is not brought back.');
    }

    public function test_cancel_and_finishing_forget_the_code_whatever_marks_it_had(): void
    {
        $this->withSession([TabletSigning::SESSION => $this->code(3600)]);
        $this->at(30);
        $this->mark()->assertNoContent();
        $this->delete(self::page())->assertStatus(303);
        $this->assertNull(session(TabletSigning::SESSION), 'Cancel forgets a code marked hidden.');

        $this->withSession([TabletSigning::SESSION => $this->code(3600)]);
        $this->mark()->assertNoContent();
        $this->api->respond('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 200, $this->request('signed'));
        $this->post(self::page().'/signature', self::press())->assertStatus(303)->assertRedirect('/hardware/tablet/'.A::id(self::CLASS_WORD));
        $this->assertNull(session(TabletSigning::SESSION), 'Finishing forgets a code marked hidden.');
    }

    public function test_a_request_that_runs_out_ends_the_code_whatever_the_page_says(): void
    {
        $this->scriptRequest('open');

        $this->at(30);
        $this->mark()->assertNoContent();
        $this->at(590);
        $this->read()->assertOk();
        $this->at(600);
        $this->assertFalse($this->live(), 'The request ran out at 600 seconds.');
        $this->mark()->assertNoContent();
        $this->read()->assertRedirect('/hardware/tablet');
    }

    public function test_a_person_under_18_is_drawn_with_their_own_part_and_a_parent_or_guardians_from_signers(): void
    {
        $this->scriptRequest('open', 'guardian');

        $document = HTMLDocument::createFromString((string) $this->get(self::page())->assertOk()->getContent(), LIBXML_NOERROR);

        $signers = array_map(static fn (Element $form): string => (string) $form->getAttribute('data-signer'), iterator_to_array($document->querySelectorAll('form[data-testid="signingForm"]')));
        $this->assertSame(['person', 'guardian'], $signers);
        $this->assertStringContainsString('A parent or guardian signs', (string) $document->body?->textContent);
    }

    public function test_the_last_part_signed_goes_back_to_check_in_which_says_they_are_checked_in_and_the_code_is_forgotten(): void
    {
        $this->api->respond('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 200, $this->request('signed'));

        $this->post(self::page().'/signature', self::press())->assertStatus(303)->assertRedirect('/hardware/tablet/'.A::id(self::CLASS_WORD));

        $body = $this->api->callsTo('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures')[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame(self::SECRET, $body['secret'] ?? null);
        $this->assertNull(session(TabletSigning::SESSION), 'The code is forgotten.');
        $answer = InPlace::part((string) $this->get('/hardware/tablet/'.A::id(self::CLASS_WORD))->assertOk()->getContent(), ShowTabletSession::ANSWER);
        $this->assertStringContainsString(TabletWords::SIGNED, $answer);
        $this->assertStringNotContainsString(SignSignatureRequest::DONE, $answer);
    }

    public function test_a_signature_with_a_second_document_left_names_it_and_offers_to_sign_it_rather_than_saying_checked_in(): void
    {
        $left = [['documentId' => A::id('shopRules'), 'title' => 'Shop rules', 'stillToSign' => ['person'], 'signers' => ['person']]];
        $signed = $this->request('signed');
        $this->api->respond('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 200, ['etag' => '"rc95d4fd3ee504d3c25e0b5d194e00710"', ...$signed, 'session' => ['etag' => '"r039333bfe8f864b9b21b40a0842e938c"', ...$signed['session'], 'toSign' => $left]]);

        $this->post(self::page().'/signature', self::press())->assertStatus(303)->assertRedirect('/hardware/tablet/'.A::id(self::CLASS_WORD));

        $page = (string) $this->get('/hardware/tablet/'.A::id(self::CLASS_WORD))->assertOk()->getContent();
        $answer = InPlace::part($page, ShowTabletSession::ANSWER);
        $this->assertStringContainsString(TabletWords::toSign('Sample Person', 'Shop rules'), $answer);
        $this->assertStringNotContainsString(TabletWords::SIGNED, $answer);
        $this->assertStringContainsString(TabletWords::sign('Shop rules'), $page);
        $this->assertStringContainsString('/check-ins/'.A::id('checkIn').'/signature-requests', $page, 'Sign makes a request for the same check-in.');
    }

    public function test_the_last_part_of_a_scan_to_sign_with_nothing_left_says_thank_you_on_the_tablets_own_page_and_forgets_the_code(): void
    {
        $this->withSession([TabletSigning::SESSION => $this->code(600, null, null)]);
        $this->api->respond('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 200, $this->request('signed', 'person', ['place' => ['toSign' => []]]));
        $this->api->respond('GET', '/api/v1/integrationKeys/current', 200, TabletSignScreenTest::current(null));

        $this->post(self::page().'/signature', self::press())->assertStatus(303)->assertRedirect('/hardware/tablet');

        $this->assertNull(session(TabletSigning::SESSION), 'The code is forgotten.');
        $html = (string) $this->get('/hardware/tablet')->assertOk()->getContent();
        $answer = InPlace::part($html, ShowTabletSession::ANSWER);
        $this->assertStringContainsString(TabletWords::SIGNED_THANKS, $answer);
        $this->assertStringContainsString('alert-success', $answer);
        $this->assertStringNotContainsString('Sample Person', $html, 'Nothing of the person.');
    }

    public function test_the_last_part_of_a_scan_to_sign_with_another_agreement_left_says_to_scan_again_for_fifteen_seconds_with_no_button(): void
    {
        $this->withSession([TabletSigning::SESSION => $this->code(600, self::CLASS_WORD, null)]);
        $left = [['documentId' => A::id('shopRules'), 'title' => 'Shop rules', 'stillToSign' => ['person'], 'signers' => ['person']]];
        $this->api->respond('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 200, $this->request('signed', 'person', ['place' => ['toSign' => $left]]));
        $this->api->respond('GET', '/api/v1/integrationKeys/current', 200, TabletSignScreenTest::current(CheckInTabletTest::pointedAt()));

        $this->post(self::page().'/signature', self::press())->assertStatus(303)->assertRedirect('/hardware/tablet/'.A::id(self::CLASS_WORD).'/agreements');

        $this->assertNull(session(TabletSigning::SESSION), 'Each agreement takes a scan of its own.');
        $html = (string) $this->get('/hardware/tablet/'.A::id(self::CLASS_WORD).'/agreements')->assertOk()->getContent();
        $answer = HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById(ShowTabletSession::ANSWER);
        $this->assertSame(TabletWords::scanAgain('Shop rules'), trim(str_replace('Warning:', '', preg_replace('/\s+/', ' ', (string) $answer?->textContent) ?? '')));
        $this->assertStringContainsString('alert-warning', (string) $answer?->innerHTML);
        $this->assertSame('15', $answer?->getAttribute('data-mh-good-for'));
        $this->assertNull($answer->querySelector('form'), 'No button: the next agreement takes a scan.');
    }

    public function test_cancel_of_a_scan_to_sign_forgets_the_code_and_goes_back_to_where_it_was_scanned_showing_nothing_of_the_person(): void
    {
        $this->scriptRequest('open');
        $this->withSession([TabletSigning::SESSION => $this->code(600, self::CLASS_WORD, null)]);
        $this->delete(self::page())->assertStatus(303)->assertRedirect('/hardware/tablet/'.A::id(self::CLASS_WORD).'/agreements');
        $this->assertNull(session(TabletSigning::SESSION));
        $this->assertStringNotContainsString('Sample Person', (string) $this->get('/hardware/tablet/'.A::id(self::CLASS_WORD).'/agreements')->assertOk()->getContent());

        $this->withSession([TabletSigning::SESSION => $this->code(600, null, null)]);
        $this->delete(self::page())->assertStatus(303)->assertRedirect('/hardware/tablet');
        $this->assertNull(session(TabletSigning::SESSION));
    }

    public function test_the_tablet_draws_the_name_with_no_autocomplete_and_the_phone_keeps_its_own(): void
    {
        $this->scriptRequest('open', 'guardian');

        $tablet = HTMLDocument::createFromString((string) $this->get(self::page())->assertOk()->getContent(), LIBXML_NOERROR);
        $this->withSession([SigningCodes::SESSION => [$this->requestId => ['secret' => self::SECRET, 'expiresAt' => $this->now->getTimestamp() + 600]]]);
        $phone = HTMLDocument::createFromString((string) $this->get('/sign/'.$this->requestId)->assertOk()->getContent(), LIBXML_NOERROR);

        $tabletFields = iterator_to_array($tablet->querySelectorAll('[data-testid="signingForm"] input:not([type="hidden"]):not([type="checkbox"])'));
        $this->assertCount(2, $tabletFields, 'The person\'s name and the parent or guardian\'s.');
        foreach ($tabletFields as $field) {
            $this->assertSame('off', $field->getAttribute('autocomplete'), 'A device people share offers no name typed before.');
        }
        foreach ($phone->querySelectorAll('[data-testid="signingForm"] input:not([type="hidden"]):not([type="checkbox"])') as $field) {
            $this->assertSame('name', $field->getAttribute('autocomplete'), 'The person\'s own phone is unchanged.');
        }
    }

    public function test_a_scan_to_sign_says_the_page_closes_and_to_scan_again_where_it_no_longer_works(): void
    {
        $this->withSession([TabletSigning::SESSION => $this->code(600, null, null)]);
        $this->scriptRequest('open');
        $open = (string) $this->get(self::page())->assertOk()->getContent();
        $this->assertStringContainsString(TabletWords::CLOSES, $open);
        $this->assertStringNotContainsString(TabletWords::GOES_BACK, $open);

        $this->scriptRequest('ended');
        $ended = (string) $this->get(self::page())->assertOk()->getContent();
        $this->assertStringContainsString(TabletWords::SIGNING_ENDED, $ended);
        $this->assertStringNotContainsString('instructor', $ended);

        $this->api->respond('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 422, A::refusal('signatureRequestRefused', 'This no longer works. Ask your instructor for a new code.'));
        $this->post(self::page().'/signature', self::press())->assertStatus(303);
        $refused = (string) $this->get(self::page())->assertOk()->getContent();
        $this->assertStringContainsString(TabletWords::SIGNING_ENDED, $refused);
        $this->assertStringNotContainsString('instructor', $refused, 'Neither the page nor the server\'s refusal asks for an instructor.');
    }

    public function test_a_minors_first_part_comes_back_to_the_tablets_page_and_keeps_the_code_for_its_wait_again(): void
    {
        $this->travelTo($this->now->addSeconds(30));
        $this->api->respond('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 200, $this->request('open', 'guardian', ['stillToSign' => ['guardian']]));

        $this->post(self::page().'/signature', self::press())->assertRedirect(self::page());

        $this->assertSame($this->now->addSeconds(30)->getTimestamp() + TabletSigning::WAIT_SECONDS, ((array) session(TabletSigning::SESSION))['until'] ?? null);
    }

    public function test_cancel_forgets_the_code_and_goes_back_to_check_in(): void
    {
        $this->delete(self::page())->assertStatus(303)->assertRedirect('/hardware/tablet/'.A::id(self::CLASS_WORD));

        $this->assertNull(session(TabletSigning::SESSION));
        $this->assertSame([], $this->api->callsBesideTheOrganization(), 'Cancel calls nothing.');
    }

    public function test_a_minute_without_a_press_or_a_read_forgets_the_code_and_the_page_and_its_read_go_back_to_check_in(): void
    {
        $this->scriptRequest('open');
        $this->travelTo($this->now->addSeconds(TabletSigning::WAIT_SECONDS));

        $this->get(self::page(), ['MH-Read-Again' => TabletSigningPlace::WAIT, 'Accept' => 'text/html'])->assertStatus(303)->assertRedirect('/hardware/tablet');
        $this->get(self::page())->assertStatus(303)->assertRedirect('/hardware/tablet');
        $this->get('/hardware/tablet/'.A::id(self::CLASS_WORD))->assertOk();

        $this->assertNull(session(TabletSigning::SESSION), 'The class\'s screen drops the code left too long.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/signatureRequests/'.$this->requestId), 'The code is not used once left too long.');
    }

    public function test_the_phones_signing_page_does_not_take_the_tablets_code(): void
    {
        $this->scriptRequest('open');

        $this->get('/sign/'.$this->requestId)->assertOk()->assertSee('data-testid="signingNotWorking"', false);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/signatureRequests/'.$this->requestId));
    }

    public function test_a_browser_that_is_not_set_up_as_hardware_goes_to_the_set_up_page(): void
    {
        $this->withSession([HardwareKeys::SESSION => null]);

        $this->get(self::page())->assertRedirect('/hardware/set-up');
        $this->post(self::page().'/signature', self::press())->assertRedirect('/hardware/set-up');
    }

    /**
     * The tablet's signing page of the request.
     */
    private function page(): string
    {
        return '/hardware/sign/'.$this->requestId;
    }

    /**
     * Move the clock to some seconds after the code was made.
     *
     * @param  int  $seconds  The seconds.
     */
    private function at(int $seconds): void
    {
        $this->travelTo($this->now->addSeconds($seconds));
    }

    /**
     * The signing page's own read of itself while shown.
     *
     * @return TestResponse<Response>
     */
    private function read(): TestResponse
    {
        return $this->get(self::page(), ['MH-Read-Again' => TabletSigningPlace::WAIT, 'Accept' => 'text/html']);
    }

    /**
     * The signing page's mark that it was hidden.
     *
     * @return TestResponse<Response>
     */
    private function mark(): TestResponse
    {
        return $this->post(self::page().'/hidden');
    }

    /**
     * Whether the code is still live: a plain load of the page, which keeps nothing, draws it.
     */
    private function live(): bool
    {
        $status = $this->get(self::page())->getStatusCode();
        $this->assertContains($status, [200, 303]);

        return $status === 200;
    }

    /**
     * The moment the kept code is forgotten, in seconds since the Unix epoch.
     */
    private function until(): ?int
    {
        $until = ((array) session(TabletSigning::SESSION))['until'] ?? null;

        return is_int($until) ? $until : null;
    }

    /**
     * The code the tablet keeps for the request, as its press made it.
     *
     * @param  int  $runsOut  The seconds after now its request runs out.
     * @param  ?string  $sessionId  The word of the class it was made at; null for a tablet not pointed at one.
     * @param  ?string  $checkInId  The word of the check-in it was made for; null for a scan to sign.
     * @return array<string, mixed>
     */
    private function code(int $runsOut = 600, ?string $sessionId = self::CLASS_WORD, ?string $checkInId = 'checkIn'): array
    {
        return ['id' => $this->requestId, 'etag' => '"r87ea7587d34c83d8534c2bb68fc3fd96"', 'secret' => self::SECRET, 'expiresAt' => $this->now->getTimestamp() + $runsOut,
            'sessionId' => $sessionId === null ? null : A::id($sessionId), 'checkInId' => $checkInId === null ? null : A::id($checkInId), 'until' => $this->now->getTimestamp() + TabletSigning::WAIT_SECONDS];
    }
}
