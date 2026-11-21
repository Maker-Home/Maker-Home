<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Http\Controllers\Hardware\Tablet\ShowTabletClass;
use App\Http\Controllers\Hardware\Tablet\TabletSigningPlace;
use App\Http\Controllers\Public\Signing\SigningCodes;
use App\Http\Controllers\Public\Signing\SignSignatureRequest;
use App\Support\Hardware\HardwareKeys;
use App\Support\Hardware\TabletSigning;
use App\Support\Hardware\TabletWords;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Feature\Signing\SigningTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\VersionPdfs;

/**
 * The waiver signed at a check-in tablet (docs/design.md HW-11, AGR-6, AGR-8), with the client faked and
 * the clock stopped: the frontend's one signing page in the tablet's frame, read with the code the
 * tablet keeps for that request alone, with nothing a touch could follow; a person under 18's two parts
 * drawn from `signers`; the last part signed goes back to check-in, which says the person is checked in,
 * and forgets the code; Cancel forgets it; two minutes without a press forget it and the page goes back;
 * and the phone's page does not take the tablet's code.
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

        $page->assertSeeInOrder(['Sample waiver', 'For Sample Person · Sample class', 'First paragraph of the waiver.', '>Sign</button>', TabletWords::CANCEL, TabletWords::GOES_BACK], false);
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

    public function test_a_link_in_the_waivers_text_is_drawn_as_its_text_alone_at_the_tablet_and_as_a_link_on_the_phone(): void
    {
        $agreement = ['documentId' => 'waiverxxxxxxxxxxxxxxxx', 'versionNumber' => 2, 'title' => 'Sample waiver', 'body' => "Read the [shop rules](https://example.org/rules) first.\n", 'bodyFormat' => 'marks', 'pdf' => null];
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
        $this->scriptRequest('open', 'person', ['agreement' => ['documentId' => A::id('pelican'), 'versionNumber' => 2, 'title' => 'Pelican release', ...VersionPdfs::fields()]]);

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
        $this->api->answer('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 200, $this->request('signed'));

        $this->post(self::page().'/signature', self::press())->assertStatus(303)->assertRedirect('/hardware/tablet/'.A::id(self::CLASS_WORD));

        $body = $this->api->callsTo('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures')[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame(self::SECRET, $body['secret'] ?? null);
        $this->assertNull(session(TabletSigning::SESSION), 'The code is forgotten.');
        $answer = InPlace::part((string) $this->get('/hardware/tablet/'.A::id(self::CLASS_WORD))->assertOk()->getContent(), ShowTabletClass::ANSWER);
        $this->assertStringContainsString(TabletWords::SIGNED, $answer);
        $this->assertStringNotContainsString(SignSignatureRequest::DONE, $answer);
    }

    public function test_a_minors_first_part_comes_back_to_the_tablets_page_and_keeps_the_code_for_its_wait_again(): void
    {
        $this->travelTo($this->now->addSeconds(30));
        $this->api->answer('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 200, $this->request('open', 'guardian', ['stillToSign' => ['guardian']]));

        $this->post(self::page().'/signature', self::press())->assertRedirect(self::page());

        $this->assertSame($this->now->addSeconds(30)->getTimestamp() + TabletSigning::WAIT_SECONDS, ((array) session(TabletSigning::SESSION))['until'] ?? null);
    }

    public function test_cancel_forgets_the_code_and_goes_back_to_check_in(): void
    {
        $this->delete(self::page())->assertStatus(303)->assertRedirect('/hardware/tablet/'.A::id(self::CLASS_WORD));

        $this->assertNull(session(TabletSigning::SESSION));
        $this->assertSame([], $this->api->callsBesideTheOrganization(), 'Cancel calls nothing.');
    }

    public function test_two_minutes_without_a_press_forget_the_code_and_the_page_and_its_read_go_back_to_check_in(): void
    {
        $this->scriptRequest('open');
        $this->travelTo($this->now->addSeconds(TabletSigning::WAIT_SECONDS));

        $this->get(self::page(), ['MH-Read-Again' => TabletSigningPlace::WAIT, 'Accept' => 'text/html'])->assertStatus(303)->assertRedirect('/hardware');
        $this->get(self::page())->assertStatus(303)->assertRedirect('/hardware');
        $this->get('/hardware/tablet/'.A::id(self::CLASS_WORD))->assertOk();

        $this->assertNull(session(TabletSigning::SESSION), 'The class\'s screen drops the code left too long.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/signatureRequests/'.$this->requestId), 'The code is not used once left too long.');
    }

    public function test_the_phones_signing_page_does_not_take_the_tablets_code(): void
    {
        $this->scriptRequest('open');

        $this->get('/sign/'.$this->requestId)->assertRedirect('/sign/notWorking');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/signatureRequests/'.$this->requestId));
    }

    public function test_a_browser_that_is_not_set_up_as_hardware_goes_to_the_set_up_page(): void
    {
        $this->withSession([HardwareKeys::SESSION => null]);

        $this->get(self::page())->assertRedirect('/hardware/setUp');
        $this->post(self::page().'/signature', self::press())->assertRedirect('/hardware/setUp');
    }

    /**
     * The tablet's signing page of the request.
     */
    private function page(): string
    {
        return '/hardware/sign/'.$this->requestId;
    }

    /**
     * The code the tablet keeps for the request, as its press made it.
     *
     * @return array<string, mixed>
     */
    private function code(): array
    {
        return ['id' => $this->requestId, 'etag' => '"r87ea7587d34c83d8534c2bb68fc3fd96"', 'secret' => self::SECRET, 'expiresAt' => $this->now->getTimestamp() + 600, 'eventId' => A::id(self::CLASS_WORD), 'until' => $this->now->getTimestamp() + TabletSigning::WAIT_SECONDS];
    }
}
