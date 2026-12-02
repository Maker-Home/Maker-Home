<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Http\Middleware\ContentSecurityHeaders;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The address that serves a file as a version of a document held it (docs/design.md CNT-4, CNT-7, SEC-19, SEC-62;
 * App\Http\Controllers\Public\Documents\ShowVersionFile), with the client's answers scripted: to a visitor and to a
 * person signed in, one call, and the file as an attachment that is not sniffed, not kept by a shared cache and runs
 * nothing, a picture keeping its type and anything else given as bytes alone; a refusal drawn in the API's words
 * with its status and no bytes.
 */
final class VersionFileTest extends PortalTestCase
{
    /** A picture's bytes. */
    private const string PICTURE = "\x89PNG\r\n\x1a\nthe bench";

    public function test_a_visitor_and_a_person_signed_in_are_given_a_picture_as_an_attachment_that_runs_nothing_in_one_call(): void
    {
        $this->api->answerFile('GET', self::api(), self::PICTURE, 'image/png', 'bench.png');
        $visitor = $this->get(self::address());
        $this->signInAsMember();
        $this->api->answerFile('GET', self::api(), self::PICTURE, 'image/png', 'bench.png');
        $member = $this->get(self::address());

        foreach ([$visitor, $member] as $file) {
            $file->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('Content-Disposition', 'attachment; filename="bench.png"')
                ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader(ContentSecurityHeaders::HEADER, ContentSecurityHeaders::FILE_POLICY)
                ->assertHeader('Cache-Control', 'no-cache, private');
            $this->assertSame(self::PICTURE, $file->getContent());
        }
        $this->assertCount(2, $this->api->callsTo('GET', self::api()), 'One call for each.');
    }

    public function test_a_file_that_is_not_a_picture_is_given_as_bytes_alone(): void
    {
        $this->api->answerFile('GET', self::api(), '<html><script>alert(1)</script></html>', 'text/html', 'bench.html');

        $this->get(self::address())->assertOk()->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('Content-Disposition', 'attachment; filename="bench.html"');
    }

    public function test_a_refusal_is_drawn_in_the_apis_words_with_its_status_and_no_bytes(): void
    {
        $this->api->answer('GET', self::api(), 403, A::refusal('permissionMissing', 'You do not have permission to read this.', permission: 'messages.document.view'));

        $page = $this->get(self::address());

        $page->assertForbidden()->assertSee('You do not have permission to read this.')->assertSee('data-code="permissionMissing"', false)->assertHeaderMissing('Content-Disposition');
        $this->assertStringStartsWith('text/html', (string) $page->headers->get('Content-Type'));
        $this->assertStringNotContainsString('the bench', (string) $page->getContent(), 'No bytes of a file are given.');
    }

    /**
     * The API's path of the file of version 2.
     */
    private static function api(): string
    {
        return '/api/v1/documents/'.A::id('pelican').'/versions/2/files/'.A::id('benchFile');
    }

    /**
     * The frontend's address of the file of version 2.
     */
    private static function address(): string
    {
        return '/documents/'.A::id('pelican').'/versions/2/files/'.A::id('benchFile');
    }
}
