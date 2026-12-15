<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\VersionPdfs;

/**
 * An agreement given as a PDF on the admin's document page and version page (docs/design.md AGR-1, CNT-4),
 * with the client's answers scripted: each draws the version's title, "PDF" and its size, and the link that
 * opens the file, with no text; a version of a document that is no longer an agreement says it opens a PDF;
 * and a version given as text is drawn as before, with no second read.
 */
final class VersionPdfAdminPagesTest extends AdminScreenTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // A document's page lists its versions under its overview, read with it: none here unless a test says.
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('pelican').'/versions', 200, A::list([]));
        // Who can read an agreement is chosen as on any document's page, from these lists.
        foreach (['plans', 'roles', 'certifications'] as $list) {
            $this->api->fallback('GET', '/api/v1/'.$list, 200, A::list([]));
        }
    }

    /** The permissions of a person who looks after documents and agreements. */
    private const array MANAGER = ['messages.document.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create', 'messages.documentSigning.delete', 'messages.documentSigning.edit'];

    public function test_the_document_page_of_an_agreement_given_as_a_pdf_draws_its_title_size_and_link(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('pelican'), 200, self::document());

        $html = (string) $this->get('/admin/documents/'.A::id('pelican'))->assertOk()->getContent();

        VersionPdfs::assertDrawn($html, A::id('pelican'), 3, 'Pelican release');
    }

    public function test_the_version_page_of_an_agreement_given_as_a_pdf_draws_its_title_size_and_link(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('pelican').'/versions/2', 200, self::version(2, VersionPdfs::fields()));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('pelican'), 200, self::document());

        $html = (string) $this->get('/admin/documents/'.A::id('pelican').'/versions/2')->assertOk()->getContent();

        VersionPdfs::assertDrawn($html, A::id('pelican'), 2, 'Pelican release');
    }

    public function test_the_version_page_of_a_pdf_of_a_document_no_longer_an_agreement_says_it_opens_a_pdf(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('pelican').'/versions/2', 200, self::version(2, VersionPdfs::fields()));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('pelican'), 200, self::document(['signing' => null]));

        $html = (string) $this->get('/admin/documents/'.A::id('pelican').'/versions/2')->assertOk()->getContent();

        VersionPdfs::assertDrawn($html, A::id('pelican'), 2, 'Pelican release', VersionPdfs::OPEN_PDF);
    }

    public function test_a_version_given_as_text_is_drawn_as_before_its_document_read_in_the_same_round(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('pelican').'/versions/2', 200, self::version(2, ['body' => "Hold the pelican by its wings.\n"]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('pelican'), 200, self::document(['signing' => null]));

        $html = (string) $this->get('/admin/documents/'.A::id('pelican').'/versions/2')->assertOk()->getContent();

        $this->assertStringContainsString('<p class="mb-0">Hold the pelican by its wings.</p>', $html);
        $this->assertStringNotContainsString('data-testid="versionPdf"', $html);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/documents/'.A::id('pelican')), 'The document is read once, for the number of its latest version.');
        $this->assertStringContainsString('2 of 3', $html);
    }

    /**
     * The agreement as the API gives it, at version 3, given as a PDF.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function document(array $fields = []): array
    {
        return ['id' => A::id('pelican'), 'etag' => '"r0816ef06efab0c34788a2cb5c38ef3b8"', 'title' => 'Pelican release', 'description' => '', ...VersionPdfs::fields(),
            'audience' => null, 'inMenu' => false, 'signing' => ['requiredFor' => [], 'holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null, 'holding' => false], 'version' => 3, 'changedAt' => A::MOMENT,
            'retiredAt' => null, 'linkUrl' => null, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => true, 'inAudience' => true], 'audienceInUse' => true, 'files' => [], ...$fields];
    }

    /**
     * A version of the agreement as the API gives it.
     *
     * @param  int  $number  Its number.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function version(int $number, array $fields = []): array
    {
        return ['etag' => '"r21f852fcdfd6f22a3696313ea7de909f"', 'documentId' => A::id('pelican'), 'number' => $number, 'title' => 'Pelican release', 'body' => "Hold the pelican.\n", 'bodyFormat' => 'plain', 'linkUrl' => null, 'pdf' => null,
            'files' => [], 'madeByPersonId' => A::id('writer'), 'signAgainBy' => null, 'createdAt' => A::MOMENT, ...$fields];
    }
}
