<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Http\Controllers\Public\Signing\ShowSignatureRequest;
use App\Http\Controllers\Public\Signing\SigningCodes;
use App\Http\Controllers\Public\Signing\SignSignatureRequest;
use App\Services\Links\LinkTokens;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\VersionPdfs;

/**
 * The page a code or a link to sign opens, and its press (docs/design.md AGR-2, AGR-6, AGR-8),
 * with the client's answers scripted and script off throughout: the agreement's title, whom it is for with
 * the class and its day, the whole text of the version the request asks, drawn as that version is drawn,
 * as typed or with the marks, and the form, in an adult's words (a minor's two parts are
 * MinorSigningPageTest's); a request
 * signed already or ended says so with no form; nothing kept for the request leads to the page that says
 * it no longer works. The press sends the version drawn, the name and the form's key, with the code's
 * secret or with nothing more for a link; without the box or the name it sends nothing and says so at that
 * field; signed, it says so and forgets what was kept; refused, it says the server's words and forgets
 * what was kept where the request no longer works for this browser, and keeps it after a new version.
 */
final class SignatureRequestPageTest extends SigningTestCase
{
    public function test_the_page_draws_the_agreements_name_whom_it_is_for_the_whole_text_and_the_form(): void
    {
        $this->holdCode();
        $this->scriptRequest('open');

        $page = $this->get('/sign/'.$this->requestId)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $page->assertSeeInOrder(['Sample agreement', 'For Sample Person · Sample class, '.$this->startsAt->format('D j F'), 'First paragraph of the agreement.', 'Second paragraph of the agreement.',
            ShowSignatureRequest::AGREE, ShowSignatureRequest::NAME_LABEL, '>Sign</button>'], false);
        $page->assertSee('name="versionNumber" value="2"', false)->assertSee('name="documentId" value="agreementxxxxxxxxxxxxx"', false)->assertSee('name="idempotencyKey"', false);
        $page->assertDontSee('A parent or guardian signs')->assertDontSee('data-testid="signingMinor"', false)->assertSee('name="signer" value="person"', false)->assertSee('<form method="post" action="/sign/'.$this->requestId.'/signature"', false);
        $this->assertSame(['secret' => self::SECRET], $this->api->callsTo('GET', '/api/v1/signatureRequests/'.$this->requestId)[0]['query']);
    }

    public function test_the_version_the_request_asks_is_drawn_as_typed_reading_no_mark_or_with_the_marks_and_nothing_else_is_read(): void
    {
        $this->holdCode();
        $this->api->answer('GET', '/api/v1/signatureRequests/'.$this->requestId, 200, $this->request('open', fields: ['agreement' => ['documentId' => A::id('agreement'), 'versionNumber' => 2, 'title' => 'Sample agreement',
            'body' => "# not a heading\n- not a list\n*not emphasis*", 'bodyFormat' => 'plain', 'pdf' => null, 'files' => []]]));
        $this->api->answer('GET', '/api/v1/signatureRequests/'.$this->requestId, 200, $this->request('open', fields: ['agreement' => ['documentId' => A::id('agreement'), 'versionNumber' => 2, 'title' => 'Sample agreement',
            'body' => "# A heading\n- An item\n*emphasis*", 'bodyFormat' => 'marks', 'pdf' => null, 'files' => []]]));

        $plain = (string) $this->get('/sign/'.$this->requestId)->assertOk()->getContent();
        $marks = (string) $this->get('/sign/'.$this->requestId)->assertOk()->getContent();

        foreach (['<p class=""># not a heading</p>', '<p class="">- not a list</p>', '<p class="mb-0">*not emphasis*</p>'] as $line) {
            $this->assertStringContainsString($line, $plain);
        }
        $this->assertStringNotContainsString('<em>', $plain, 'A version kept as typed reads no mark.');
        $this->assertStringNotContainsString('<li>', $plain);
        $this->assertStringContainsString('<h3 class="mt-3">A heading</h3>', $marks);
        $this->assertStringContainsString('<li>An item</li>', $marks);
        $this->assertStringContainsString('<em>emphasis</em>', $marks);
        $this->assertStringContainsString('name="versionNumber" value="2"', $marks, 'The form names the version drawn.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/documents/'.A::id('agreement').'/versions/2'), 'The text drawn is the one the request gives.');
    }

    public function test_a_version_given_as_a_pdf_draws_its_title_size_and_link_above_the_form(): void
    {
        $this->holdCode();
        $this->scriptRequest('open', fields: ['agreement' => ['documentId' => A::id('pelican'), 'versionNumber' => 2, 'title' => 'Pelican release', ...VersionPdfs::fields(), 'files' => []]]);

        $html = (string) $this->get('/sign/'.$this->requestId)->assertOk()->getContent();

        VersionPdfs::assertDrawn($html, A::id('pelican'), 2, 'Pelican release');
        $this->assertGreaterThan(strpos($html, 'data-testid="openVersionPdf"'), strpos($html, 'data-testid="signingForm"'), 'The form stands under the link.');
        $this->assertStringContainsString('name="versionNumber" value="2"', $html, 'The form names the version drawn.');
    }

    public function test_the_class_day_is_written_in_the_organizations_time_zone(): void
    {
        $this->api->answer('GET', '/api/v1/organization', 200, A::organization('Pacific/Kiritimati'));
        $this->startsAt = $this->startsAt->setTime(23, 0);
        $this->holdCode();
        $this->scriptRequest('open');

        $this->get('/sign/'.$this->requestId)->assertOk()->assertSee('Sample class, '.$this->startsAt->addDay()->format('D j F'));
    }

    public function test_a_request_made_for_a_person_draws_whom_it_is_for_with_no_class_and_once_signed_says_they_may_close_it(): void
    {
        $this->holdCode();
        $this->scriptRequest('open', fields: ['event' => null]);

        $page = $this->get('/sign/'.$this->requestId)->assertOk();
        $page->assertSeeInOrder(['Sample agreement', 'For Sample Person', 'First paragraph of the agreement.', '>Sign</button>'], false)->assertDontSee('Sample class')->assertDontSee('For Sample Person ·');

        $this->api->answer('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 200, $this->request('signed', fields: ['event' => null]));
        $this->post('/sign/'.$this->requestId.'/signature', self::press())->assertStatus(303)->assertRedirect('/sign/'.$this->requestId);
        $this->get('/sign/'.$this->requestId)->assertOk()->assertSeeInOrder([SignSignatureRequest::DONE_FOR_PERSON, 'Sample agreement', 'For Sample Person'])->assertDontSee(SignSignatureRequest::DONE)->assertDontSee('Sample class');
    }

    public function test_a_request_signed_already_says_so_and_draws_no_form(): void
    {
        $this->holdCode();
        $this->scriptRequest('signed');

        $this->get('/sign/'.$this->requestId)->assertOk()->assertSee(ShowSignatureRequest::SIGNED_ALREADY)->assertDontSee('>Sign</button>', false);
    }

    public function test_a_request_ended_says_it_no_longer_works_and_draws_no_form(): void
    {
        $this->holdCode();
        $this->scriptRequest('ended');

        $this->get('/sign/'.$this->requestId)->assertOk()->assertSee(ShowSignatureRequest::ENDED)->assertDontSee('>Sign</button>', false);
    }

    public function test_with_nothing_kept_or_only_for_another_request_the_page_and_the_press_go_to_the_page_that_says_it_no_longer_works(): void
    {
        $other = A::id('anotherSignatureRequest');
        $this->holdCode($other);
        $this->holdToken($other);

        $this->get('/sign/'.$this->requestId)->assertStatus(303)->assertRedirect('/sign/notWorking');
        $this->post('/sign/'.$this->requestId.'/signature', self::press())->assertStatus(303)->assertRedirect('/sign/notWorking');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/signatureRequests/'.$this->requestId));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures'));
    }

    public function test_a_read_answered_not_found_forgets_what_was_kept_and_goes_to_the_page_that_says_it_no_longer_works(): void
    {
        $this->holdToken();
        $this->api->answer('GET', '/api/v1/signatureRequests/'.$this->requestId, 404, A::refusal('notFound', 'There is no such signature request.'));

        $this->get('/sign/'.$this->requestId)->assertStatus(303)->assertRedirect('/sign/notWorking');

        $this->assertSame([], session(LinkTokens::SESSION));
    }

    public function test_the_press_with_a_code_sends_its_secret_the_version_the_name_and_the_key_and_once_signed_says_so_and_forgets_the_code(): void
    {
        $this->holdCode();
        $this->api->answer('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 200, $this->request('signed'));

        $this->post('/sign/'.$this->requestId.'/signature', self::press(['nameAsSigned' => '  Sample Person ']))->assertStatus(303)->assertRedirect('/sign/'.$this->requestId);
        $page = $this->get('/sign/'.$this->requestId)->assertOk();

        $call = $this->api->callsTo('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures')[0];
        $body = $call['body'];
        $this->assertIsArray($body);
        ksort($body);
        $this->assertSame(['documentId' => 'agreementxxxxxxxxxxxxx', 'nameAsSigned' => 'Sample Person', 'secret' => self::SECRET, 'signer' => 'person', 'versionNumber' => 2], $body);
        $this->assertSame(str_repeat('c', 32), $call['headers']['Idempotency-Key'] ?? null);
        $page->assertSeeInOrder([SignSignatureRequest::DONE, 'Sample agreement', 'For Sample Person · Sample class'])->assertSee('alert-success', false)->assertDontSee('>Sign</button>', false);
        $this->assertSame([], session(SigningCodes::SESSION));
        $this->get('/sign/'.$this->requestId)->assertRedirect('/sign/notWorking');
    }

    public function test_the_press_with_a_link_sends_no_secret_and_once_signed_forgets_the_token(): void
    {
        $this->holdToken();
        $this->api->answer('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 200, $this->request('signed'));

        $this->post('/sign/'.$this->requestId.'/signature', self::press())->assertStatus(303)->assertRedirect('/sign/'.$this->requestId);

        $body = $this->api->callsTo('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures')[0]['body'];
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('secret', $body);
        $this->assertSame([], session(LinkTokens::SESSION));
    }

    public function test_without_the_box_or_the_name_nothing_is_sent_and_the_page_says_so_at_that_field_keeping_the_name(): void
    {
        $this->holdCode();
        $this->scriptRequest('open');

        $this->post('/sign/'.$this->requestId.'/signature', self::press(['agreed' => '']))->assertStatus(303)->assertRedirect('/sign/'.$this->requestId);
        $unticked = $this->get('/sign/'.$this->requestId)->assertOk();
        $this->post('/sign/'.$this->requestId.'/signature', self::press(['nameAsSigned' => '   ']))->assertStatus(303);
        $unnamed = $this->get('/sign/'.$this->requestId)->assertOk();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures'));
        $unticked->assertSeeInOrder([SignSignatureRequest::NOT_TICKED, ShowSignatureRequest::NAME_LABEL])->assertSee('value="Sample Person"', false)->assertDontSee(SignSignatureRequest::NO_NAME)->assertDontSee('data-testid="signingRefused"', false);
        $unnamed->assertSeeInOrder([ShowSignatureRequest::NAME_LABEL, SignSignatureRequest::NO_NAME])->assertDontSee(SignSignatureRequest::NOT_TICKED);
        $this->assertSame(self::SECRET, session(SigningCodes::SESSION)[$this->requestId]['secret'] ?? null, 'The code is kept.');
    }

    public function test_a_new_version_draws_the_page_again_with_it_and_the_servers_words_and_keeps_the_code(): void
    {
        $this->holdCode();
        $this->api->answer('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 409, A::refusal('versionNotCurrent', 'A newer version of this agreement has taken effect. Read it and sign that one.'));
        $this->scriptRequest('open', 'person', ['agreement' => ['documentId' => 'agreementxxxxxxxxxxxxx', 'versionNumber' => 3, 'title' => 'Sample agreement', 'body' => 'The newer text of the agreement.', 'bodyFormat' => 'plain', 'pdf' => null, 'files' => []]]);

        $this->post('/sign/'.$this->requestId.'/signature', self::press())->assertStatus(303)->assertRedirect('/sign/'.$this->requestId);
        $page = $this->get('/sign/'.$this->requestId)->assertOk();

        $page->assertSeeInOrder(['The newer text of the agreement.', 'A newer version of this agreement has taken effect.', '>Sign</button>'], false)->assertSee('name="versionNumber" value="3"', false);
        $this->assertSame(self::SECRET, session(SigningCodes::SESSION)[$this->requestId]['secret'] ?? null);
    }

    public function test_a_document_that_no_longer_asks_one_says_the_servers_words_as_a_refusal_draws_no_form_and_forgets_the_code(): void
    {
        $this->holdCode();
        $this->scriptRequest('open');
        $words = 'This is no longer asked of you. Nothing was signed.';
        $this->api->answer('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 422, A::refusal('unknownReference', $words, ['documentId' => 'This agreement is no longer asked.']));

        $this->post('/sign/'.$this->requestId.'/signature', self::press())->assertStatus(303)->assertRedirect('/sign/'.$this->requestId);
        $page = $this->get('/sign/'.$this->requestId)->assertOk();

        $page->assertSee('data-code="unknownReference"', false)->assertSee(e($words), false)->assertDontSee('>Sign</button>', false)->assertDontSee('data-testid="done"', false);
        $this->assertNull(session(SigningCodes::SESSION)[$this->requestId] ?? null, 'The code is forgotten, so nothing is pressed again.');
    }

    public function test_a_request_that_no_longer_works_says_the_servers_words_draws_no_form_and_forgets_the_code(): void
    {
        $this->holdCode();
        $this->api->answer('POST', '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures', 422, A::refusal('signatureRequestRefused', 'This no longer works. Ask your instructor for a new code.'));

        $this->post('/sign/'.$this->requestId.'/signature', self::press())->assertStatus(303)->assertRedirect('/sign/'.$this->requestId);
        $page = $this->get('/sign/'.$this->requestId)->assertOk();

        $page->assertSee('This no longer works. Ask your instructor for a new code.')->assertDontSee('>Sign</button>', false);
        $this->assertSame([], session(SigningCodes::SESSION));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/signatureRequests/'.$this->requestId), 'Nothing kept is read with.');
    }

    public function test_where_the_request_cannot_be_read_the_page_is_titled_sign_an_agreement_with_the_servers_words(): void
    {
        $this->holdCode();
        $this->api->answer('GET', '/api/v1/signatureRequests/'.$this->requestId, 503, A::refusal('unavailable', 'The member system is not answering. Try again in a minute.'));

        $page = $this->get('/sign/'.$this->requestId)->assertOk();

        $page->assertSeeInOrder(['Sign an agreement', 'The member system is not answering. Try again in a minute.'])->assertDontSee('>Sign</button>', false);
    }
}
