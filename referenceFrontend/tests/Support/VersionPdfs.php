<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * A version given as a PDF, as the API answers it, and what a page that draws such a version must hold
 * (docs/design.md AGR-1, AGR-2; <x-feature::documents.version-body>): the block with the version's title, "PDF" and its size,
 * and the link that opens the file, with no text of the version and nothing that draws the PDF inside
 * the page.
 */
final class VersionPdfs
{
    /** The size of the file every test scripts, in bytes. */
    public const int SIZE_BYTES = 1234567;

    /** The size as a page writes it. */
    public const string SIZE = '1.2 MB';

    /** The link's words on a page of an agreement. */
    public const string OPEN_AGREEMENT = 'Open the agreement (PDF)';

    /** The link's words on a page of a document that is not an agreement. */
    public const string OPEN_PDF = 'Open the PDF';

    /**
     * The fields of a version that make it a PDF, as the API answers them: an empty body, the format
     * `pdf`, and the file's size and digest.
     *
     * @return array{body: string, bodyFormat: string, pdf: array{sizeBytes: int, sha256: string}}
     */
    public static function fields(): array
    {
        return ['body' => '', 'bodyFormat' => 'pdf', 'pdf' => ['sizeBytes' => self::SIZE_BYTES, 'sha256' => str_repeat('a1', 32)]];
    }

    /**
     * Assert that a page draws the PDF of a version, and draws it only as a link.
     *
     * @param  string  $html  The page.
     * @param  string  $documentId  The document's id.
     * @param  int  $number  The version's number.
     * @param  string  $title  The version's title.
     * @param  string  $words  The link's words.
     */
    public static function assertDrawn(string $html, string $documentId, int $number, string $title, string $words = self::OPEN_AGREEMENT): void
    {
        $address = '/documents/'.$documentId.'/versions/'.$number.'/pdf';
        Assert::assertMatchesRegularExpression('#data-testid="versionPdf">\s*<p class="fw-bold mb-1">'.preg_quote(e($title), '#').'</p>\s*<p class="text-secondary">PDF, '.preg_quote(self::SIZE, '#')
            .'</p>\s*<a class="btn btn-primary" href="'.preg_quote($address, '#').'" data-testid="openVersionPdf">'.preg_quote(e($words), '#').'</a>#', $html, 'The page draws the PDF\'s title, size and link.');
        Assert::assertSame(1, substr_count($html, 'data-testid="versionPdf"'), 'The PDF is drawn once.');
        foreach (['<iframe', '<embed', '<object', 'pdf.js', 'data-testid="pageEmpty"'] as $never) {
            Assert::assertStringNotContainsString($never, $html, 'The PDF is never drawn inside the page.');
        }
    }
}
