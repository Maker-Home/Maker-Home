<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Documents\DocumentForm;
use App\Services\Admin\AdminFeedback;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * An agreement's next version given as a PDF on Edit's form (docs/design.md AGR-1, AGR-3, CNT-7), with the
 * client faked: Type, Text or PDF, starting at the document's own, and PDF drawn disabled with why on a
 * document that need not be signed; with PDF, the one publish with the file's bytes in base64, the title,
 * the day and the key, its sentence, and "Nothing was changed." where the answer is the version drawn
 * from; no file and a file over the limit answered on the field with nothing sent; the server's refusals
 * drawn in its words with the title put back and the file not; the key kept after an outcome not known;
 * Text sent as before; and the badge PDF on the versions list.
 */
final class DocumentPdfFormTest extends AdminScreenTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // A document's page reads the three lists Who can read it is chosen from, where it is drawn to choose from: empty here unless a test says.
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([]));
        // A document's page lists its versions under its overview, read with it: none here unless a test says.
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('kilnForm').'/versions', 200, A::list([]));
    }

    /** The permissions of a person who looks after documents and agreements. */
    private const array MANAGER = ['messages.document.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create', 'messages.documentSigning.delete', 'messages.documentSigning.edit'];

    /** The version tag of the agreement as the API answers it. */
    private const string TAG = '"r5d0c1e2f3a4b5c6d7e8f9a0b1c2d3e4f"';

    /** The idempotency key the form carries. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /**
     * The kiln's release form as the API gives it: an agreement at version 2, written as text.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function agreement(array $fields = []): array
    {
        return ['id' => A::id('kilnForm'), 'etag' => self::TAG, 'title' => 'Kiln release form', 'body' => "I load the kiln with care.\n", 'bodyFormat' => 'marks', 'pdf' => null,
            'audience' => null, 'inMenu' => false, 'signing' => ['holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null, 'holding' => false], 'version' => 2, 'changedAt' => A::MOMENT,
            'retiredAt' => null, 'linkAddress' => null, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true], 'audienceInUse' => true, 'files' => [], ...$fields];
    }

    /**
     * A version of the kiln's release form as the API gives it.
     *
     * @param  int  $number  Its number.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function version(int $number, array $fields = []): array
    {
        return ['etag' => '"r6e1d2f3a4b5c6d7e8f9a0b1c2d3e4f5a"', 'documentId' => A::id('kilnForm'), 'number' => $number, 'title' => 'Kiln release form', 'body' => "I load the kiln with care.\n", 'bodyFormat' => 'marks', 'linkAddress' => null, 'pdf' => null,
            'files' => [], 'madeByPersonId' => A::id('writer'), 'signAgainBy' => null, 'createdAt' => A::MOMENT, ...$fields];
    }

    /** The release form's page. */
    private static function page(): string
    {
        return '/admin/documents/'.A::id('kilnForm');
    }

    /** The publish's path at the API. */
    private static function versions(): string
    {
        return '/api/v1/documents/'.A::id('kilnForm').'/versions';
    }

    /**
     * A PDF file chosen in the form.
     *
     * @param  string  $bytes  Its bytes.
     */
    private static function pdf(string $bytes): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('kiln.pdf', $bytes);
    }

    /**
     * Send Publish version's form with PDF chosen, as a browser sends it from its page.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @param  ?UploadedFile  $file  The file chosen; null for none.
     * @return TestResponse<Response>
     */
    private function sendPdf(array $fields = [], ?UploadedFile $file = null): TestResponse
    {
        return $this->call('POST', self::page().'/versions', ['bodyType' => 'pdf', 'title' => 'Kiln release form', 'body' => '', 'etag' => self::TAG, 'idempotencyKey' => self::KEY, ...$fields],
            [], $file === null ? [] : ['pdf' => $file]);
    }

    public function test_an_agreement_standing_at_a_pdf_draws_type_with_pdf_chosen_and_the_pdf_file_in_place_of_the_text(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('kilnForm'), 200, self::agreement(['body' => '', 'bodyFormat' => 'pdf', 'pdf' => ['sizeBytes' => 1200, 'sha256' => str_repeat('a', 64)]]));

        $form = $this->get(self::page().'/versions/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Type', 'Text', 'PDF', 'Title', 'PDF file', 'A PDF, up to 5 MB. If the form comes back, choose the file again.', 'Body', 'Preview', 'Require everyone to sign again']);
        $html = (string) $form->getContent();
        $this->assertMatchesRegularExpression('/name="bodyType" value="pdf" checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="bodyType" value="text" checked/', $html);
        $form->assertSee('enctype="multipart/form-data"', false)->assertSee('accept="application/pdf" data-testid="pdfFile"', false);
        $form->assertSee('data-mh-shown-when="bodyType:pdf"', false)->assertSee('data-mh-shown-when="bodyType:text"', false);
    }

    public function test_a_document_that_need_not_be_signed_draws_pdf_disabled_with_why_and_text_chosen(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('kilnForm'), 200, self::agreement(['title' => 'Bench etiquette notes', 'signing' => null]));
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([]));

        $form = $this->get(self::page());

        $html = (string) $form->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="bodyType" value="text" checked/', $html);
        $this->assertMatchesRegularExpression('/name="bodyType" value="pdf"\s+disabled[^>]*aria-describedby="document-bodyType-hint"/', $html);
        $form->assertSee(DocumentForm::PDF_ONLY_AGREEMENT)->assertDontSee('data-testid="pdfFile"', false);
    }

    public function test_with_pdf_chosen_the_save_sends_the_bytes_in_base64_with_the_title_the_day_and_the_key_in_one_call(): void
    {
        $this->signInHolding(self::MANAGER);
        $bytes = "%PDF-1.7\nkiln release form\n%%EOF\n";
        $this->api->answer('GET', '/api/v1/documents/'.A::id('kilnForm'), 200, self::agreement());
        $this->api->answer('POST', self::versions(), 201, self::agreement(['version' => 3, 'body' => '', 'bodyFormat' => 'pdf', 'pdf' => ['sizeBytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]]));

        $this->sendPdf(['signAgain' => 'yes', 'signAgainBy' => '2030-02-01'], self::pdf($bytes))
            ->assertRedirect(self::page());

        $calls = $this->api->callsTo('POST', self::versions());
        $this->assertCount(1, $calls);
        $body = $calls[0]['body'];
        $sent = is_string($body['pdfBase64'] ?? null) ? $body['pdfBase64'] : '';
        $this->assertSame(hash('sha256', base64_encode($bytes)), hash('sha256', $sent), 'The PDF goes as its bytes in base64.');
        unset($body['pdfBase64']);
        $this->assertSame(['title' => 'Kiln release form', 'signAgainBy' => '2030-02-01'], $body, 'No body goes beside the PDF.');
        $this->assertSame(self::KEY, $calls[0]['headers']['Idempotency-Key'] ?? null);
        $this->assertSame(self::TAG, $calls[0]['headers']['If-Match'] ?? null);
        $this->assertSame('Version 3 of Kiln release form is published. Everyone who signed an earlier version must sign it by 1 Feb 2030.', session(AdminFeedback::DONE));
    }

    public function test_no_file_and_a_file_one_byte_over_the_limit_are_answered_on_the_field_and_send_nothing(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('kilnForm'), 200, self::agreement());

        $this->assertBackWithRefusal($this->sendPdf(), self::page().'/versions/new', 'Choose a PDF file.', 'document-pdf');
        $this->assertBackWithRefusal($this->sendPdf([], self::pdf(str_repeat('x', DocumentForm::PDF_MOST_BYTES + 1))), self::page().'/versions/new', 'A PDF can be at most 5 MB.', 'document-pdf');

        $this->assertSame([], $this->api->callsTo('POST', self::versions()));
    }

    public function test_a_refused_file_comes_back_in_the_servers_words_beside_the_pdf_file_with_the_title_kept_and_the_file_not(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('kilnForm'), 200, self::agreement());
        $this->api->answer('POST', self::versions(), 422, A::refusal('fileRefused', 'The file was refused.', ['pdfBase64' => 'An agreement\'s PDF must be a PDF file of up to 5 MB.']));

        $this->sendPdf(['title' => 'Kiln release form, revised'], self::pdf('not a pdf at all'))->assertRedirect(self::page().'/versions/new');
        $this->assertArrayNotHasKey('pdf', (array) session('_old_input'), 'The file is never kept.');
        $form = $this->get(self::page().'/versions/new');

        $html = (string) $form->getContent();
        $form->assertSee('The file was refused.')->assertSee('value="Kiln release form, revised"', false)->assertSee('If the form comes back, choose the file again.');
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="document-pdf"/', $html);
        $this->assertMatchesRegularExpression('#id="document-pdf-error">An agreement&\#039;s PDF must be a PDF file of up to 5 MB\.</div>#', $html);
        $this->assertMatchesRegularExpression('/name="bodyType" value="pdf" checked/', $html, 'The Type sent is put back.');
    }

    public function test_a_document_that_cannot_be_a_pdf_comes_back_in_the_servers_words(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('kilnForm'), 200, self::agreement());
        $this->api->answer('POST', self::versions(), 409, A::refusal('documentNotAgreement', 'Only an agreement can be given as a PDF.'));

        $this->assertBackWithRefusal($this->sendPdf([], self::pdf("%PDF-1.7\n")), self::page().'/versions/new', 'Only an agreement can be given as a PDF.');
    }

    public function test_each_press_after_a_refusal_shows_only_its_own_answer_and_carries_the_key_the_form_was_drawn_with(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('kilnForm'), 200, self::agreement());
        $this->api->answer('POST', self::versions(), 422, A::refusal('fileRefused', 'The file was refused.', ['pdfBase64' => 'An agreement\'s PDF must be a PDF file of up to 5 MB.']));
        $this->api->answer('POST', self::versions(), 400, A::refusal('malformed', 'Check the day to sign again by.', ['signAgainBy' => 'Choose a day after today, so that people have time to sign.']));
        $this->api->answer('POST', self::versions(), 201, self::agreement(['version' => 3, 'body' => '', 'bodyFormat' => 'pdf', 'pdf' => ['sizeBytes' => 9, 'sha256' => str_repeat('d', 64)]]));
        $edit = self::page().'/versions/new';
        $keyOf = function (string $html): string {
            $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', $html, $found), 'The form carries a key.');

            return $found[1] ?? '';
        };
        $press = fn (string $key, array $fields): TestResponse => $this->call('POST', self::page().'/versions',
            ['bodyType' => 'pdf', 'title' => 'Kiln release form', 'etag' => self::TAG, 'idempotencyKey' => $key, ...$fields],
            [], ['pdf' => self::pdf("%PDF-1.7\n")]);

        $first = $keyOf((string) $this->get($edit)->assertOk()->getContent());
        $press($first, [])->assertRedirect($edit);
        $refused = (string) $this->get($edit)->getContent();
        $this->assertStringContainsString('id="document-pdf-error">An agreement&#039;s PDF must be a PDF file of up to 5 MB.</div>', $refused);
        $second = $keyOf($refused);
        $this->assertNotSame($first, $second, 'A file refused is a sending whose outcome is known, so the form changed carries a new key.');

        $press($second, ['signAgain' => 'yes', 'signAgainBy' => '2030-01-15'])->assertRedirect($edit);
        $other = (string) $this->get($edit)->getContent();
        $this->assertStringContainsString('Check the day to sign again by.', $other);
        $this->assertStringNotContainsString('The file was refused.', $other);
        $this->assertStringNotContainsString('document-pdf-error', $other);
        $third = $keyOf($other);

        $press($third, [])->assertRedirect(self::page());
        $this->api->answer('GET', '/api/v1/documents/'.A::id('kilnForm').'/versions', 200, A::list([]));
        $page = (string) $this->get(self::page())->getContent();
        $this->assertStringNotContainsString('The file was refused.', $page);
        $this->assertStringNotContainsString('Check the day to sign again by.', $page);
        $this->assertSame([$first, $second, $third], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $this->api->callsTo('POST', self::versions())));
    }

    public function test_after_an_outcome_not_known_the_form_carries_the_same_key_again(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('kilnForm'), 200, self::agreement());
        $this->api->answer('POST', self::versions(), 503, A::refusal('unavailable', 'The member system is busy. Try again in a moment.'));

        $this->sendPdf([], self::pdf("%PDF-1.7\n"))->assertRedirect(self::page().'/versions/new');
        $again = $this->get(self::page().'/versions/new');

        $again->assertSee('name="idempotencyKey" value="'.self::KEY.'"', false)->assertSee('The member system is busy. Try again in a moment.');
    }

    public function test_an_answer_at_the_version_drawn_from_says_nothing_was_changed(): void
    {
        $this->signInHolding(self::MANAGER);
        $bytes = "%PDF-1.7\nthe same\n";
        $standing = self::agreement(['body' => '', 'bodyFormat' => 'pdf', 'pdf' => ['sizeBytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]]);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('kilnForm'), 200, $standing);
        $this->api->answer('POST', self::versions(), 201, $standing);

        $this->sendPdf([], self::pdf($bytes))->assertRedirect(self::page());

        $this->assertCount(1, $this->api->callsTo('POST', self::versions()));
        $this->assertSame('Nothing was changed.', session(AdminFeedback::DONE));
    }

    public function test_with_text_chosen_the_save_sends_the_body_as_before(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('kilnForm'), 200, self::agreement(['body' => '', 'bodyFormat' => 'pdf', 'pdf' => ['sizeBytes' => 10, 'sha256' => str_repeat('b', 64)]]));
        $this->api->answer('POST', self::versions(), 201, self::agreement(['version' => 3]));

        $this->post(self::page().'/versions', ['bodyType' => 'text', 'title' => 'Kiln release form', 'body' => 'I unload the kiln cold.', 'etag' => self::TAG, 'idempotencyKey' => self::KEY])
            ->assertRedirect(self::page());

        $this->assertSame(['title' => 'Kiln release form', 'body' => 'I unload the kiln cold.'], $this->api->callsTo('POST', self::versions())[0]['body']);
        $this->assertSame('Version 3 of Kiln release form is published. Everyone who signed an earlier version stays current.', session(AdminFeedback::DONE));
    }

    public function test_the_versions_list_marks_a_version_given_as_a_pdf(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('kilnForm'), 200, self::agreement());
        $this->api->answer('GET', self::versions(), 200, A::list([self::version(1), self::version(2, ['body' => '', 'bodyFormat' => 'pdf', 'pdf' => ['sizeBytes' => 10, 'sha256' => str_repeat('c', 64)]])]));

        $html = (string) $this->get(self::page())->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-testid="versionPdf"'));
        $this->assertStringContainsString('Kiln release form <span class="badge bg-secondary-lt" data-testid="versionPdf">PDF</span>', $html);
    }
}
