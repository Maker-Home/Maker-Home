<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiTransport;
use App\Http\Controllers\Public\Documents\ShowVersionPdf;
use App\Http\Middleware\ContentSecurityHeaders;
use Dom\Element;
use Dom\HTMLDocument;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Http\Response as PageResponse;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\RespondsTogetherInTurn;

/**
 * The address that serves the PDF of a version given as one (docs/design.md AGR-1, AGR-2, SEC-17, SEC-19;
 * App\Http\Controllers\Public\Documents\ShowVersionPdf), with the client's answers scripted: to a visitor
 * and to a person signed in, one call, and the file with exactly the headers that make it an attachment of
 * type PDF that is not sniffed, not kept and runs nothing, under the file's own policy in place of the
 * page policy; any other type given as bytes alone; a disposition that is not an attachment given as one;
 * a refusal drawn in the API's words with its status and no bytes, with no menu and no link but Back to
 * the frontend's page the person came from; and every other answer of the frontend
 * given the page policy, whatever policy it carried.
 */
final class VersionPdfTest extends PortalTestCase
{
    /** The file's bytes. */
    public const string BYTES = "%PDF-1.7\n%pelican release\n%%EOF\n";

    /** The disposition the API gives. */
    private const string DISPOSITION = 'attachment; filename="pelican-release-2.pdf"';

    public function test_a_visitor_is_given_the_file_with_exactly_the_headers_of_a_file_that_runs_nothing_in_one_call(): void
    {
        $this->api->respondWithFile('GET', self::api(), self::BYTES, 'application/pdf', 'pelican-release-2.pdf');

        $file = $this->get(self::url());

        self::assertServedAsFile($file, 'application/pdf');
        $this->assertCount(1, $this->api->calls, 'The file is one call.');
        $this->assertCount(1, $this->api->callsTo('GET', self::api()));
    }

    public function test_a_person_signed_in_is_given_the_file_with_exactly_the_same_headers_in_one_call(): void
    {
        $this->signInAsMember();
        $this->api->respondWithFile('GET', self::api(), self::BYTES, 'application/pdf', 'pelican-release-2.pdf');

        $file = $this->get(self::url());

        self::assertServedAsFile($file, 'application/pdf');
        $this->assertCount(1, $this->api->callsTo('GET', self::api()), 'The file is one call.');
        $this->assertSame([], array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['path'] !== self::api() && ! str_starts_with($call['path'], '/api/v1/people/'))), 'Nothing else is read for the file.');
    }

    public function test_a_type_the_api_gives_other_than_pdf_is_given_as_bytes_alone(): void
    {
        $this->api->respondWithFile('GET', self::api(), '<html><script>alert(1)</script></html>', 'text/html', 'pelican.html');

        $file = $this->get(self::url());

        self::assertServedAsFile($file, 'application/octet-stream', 'attachment; filename="pelican.html"', '<html><script>alert(1)</script></html>');
    }

    public function test_a_disposition_that_is_not_an_attachment_is_given_as_one(): void
    {
        $this->app->instance(ApiClient::class, new ApiClient(new class implements ApiTransport
        {
            use RespondsTogetherInTurn;

            /**
             * Answer every call with the file, under a disposition the client takes and that is not an attachment.
             *
             * @param  string  $method  The HTTP method.
             * @param  string  $path  The path.
             * @param  array<string, string>  $query  The query's fields.
             * @param  array<string, mixed>|string|null  $body  The body.
             * @param  array<string, string>  $headers  The operation's headers.
             */
            #[\Override]
            public function send(string $method, string $path, array $query, #[\SensitiveParameter] array|string|null $body, array $headers): Response
            {
                return new Response(new PsrResponse(200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachmentinline; filename="pelican.pdf"'], VersionPdfTest::BYTES));
            }
        }));

        $file = $this->get(self::url());

        self::assertServedAsFile($file, 'application/pdf', 'attachment');
    }

    public function test_a_refusal_is_drawn_in_the_apis_words_with_its_status_and_no_bytes(): void
    {
        $this->api->respond('GET', self::api(), 404, A::refusal('notFound', 'There is no such agreement.'));
        $this->api->respond('GET', self::api(), 403, A::refusal('permissionMissing', 'You do not have permission to read this.', permission: 'messages.document.view'));

        $missing = $this->get(self::url());
        $forbidden = $this->get(self::url());

        $missing->assertNotFound()->assertSee('There is no such agreement.')->assertSee('data-code="notFound"', false)->assertSee('<title>Agreement', false);
        $forbidden->assertForbidden()->assertSee('You do not have permission to read this.')->assertSee('data-code="permissionMissing"', false);
        foreach ([$missing, $forbidden] as $page) {
            $this->assertStringNotContainsString('%PDF', (string) $page->getContent(), 'No bytes of a file are given.');
            $this->assertStringStartsWith('text/html', (string) $page->headers->get('Content-Type'));
            $page->assertHeaderMissing('Content-Disposition');
            $page->assertHeader(ContentSecurityHeaders::HEADER, ContentSecurityHeaders::POLICY);
        }
        $this->assertCount(2, $this->api->callsTo('GET', self::api()), 'One call for each.');
    }

    public function test_a_refusal_as_a_public_page_carries_its_canonical_address_and_a_sentence(): void
    {
        $this->api->respond('GET', self::api(), 404, A::refusal('notFound', 'There is no such agreement.'));

        $page = (string) $this->get(self::url())->assertNotFound()->getContent();

        $this->assertStringContainsString('<link rel="canonical" href="http://localhost'.self::url().'">', $page);
        $this->assertStringContainsString('<meta name="description" content="'.ShowVersionPdf::DESCRIPTION.'">', $page);
        $this->assertStringNotContainsString('noindex', $page);
    }

    public function test_a_refusal_is_drawn_with_no_menu_and_no_link_but_back_to_the_frontends_page_the_person_came_from(): void
    {
        $this->api->respond('GET', self::api(), 429, A::refusal('overLimit', 'Too many requests just now. Try again in a minute.'));
        $this->api->respond('GET', self::api(), 429, A::refusal('overLimit', 'Too many requests just now. Try again in a minute.'));
        $tablet = '/hardware/sign/'.A::id('heron');

        $fromTablet = $this->get(self::url(), ['Referer' => 'http://localhost'.$tablet.'?from=secret']);
        $fromElsewhere = $this->get(self::url(), ['Referer' => 'https://elsewhere.test'.$tablet]);

        foreach ([$fromTablet, $fromElsewhere] as $page) {
            $page->assertStatus(429)->assertSee('Too many requests just now. Try again in a minute.');
            $html = (string) $page->getContent();
            $this->assertStringNotContainsString('mh-menu-button', $html, 'No menu.');
            $this->assertStringNotContainsString('data-testid="signInLink"', $html, 'No sign-in link.');
            $this->assertStringNotContainsString('data-testid="sourceLink"', $html);
        }
        $this->assertSame([$tablet], self::links($fromTablet), 'Back, by the path alone, is the one link.');
        $this->assertSame([], self::links($fromElsewhere), 'No link where the page came from another site.');
    }

    public function test_every_other_answer_is_given_the_page_policy_whatever_it_carried(): void
    {
        $layer = $this->app->make(ContentSecurityHeaders::class);
        $carrying = static fn (?string $policy): \Closure => static fn (Request $request): SymfonyResponse => new PageResponse('page', 200, $policy === null ? [] : [ContentSecurityHeaders::HEADER => $policy]);

        $none = $layer->handle(Request::create('/sessions'), $carrying(null));
        $looser = $layer->handle(Request::create('/sessions'), $carrying("default-src *; script-src 'unsafe-inline'"));
        $almost = $layer->handle(Request::create('/sessions'), $carrying("default-src 'none'"));
        $file = $layer->handle(Request::create('/sessions'), $carrying(ContentSecurityHeaders::FILE_POLICY));

        $this->assertSame(ContentSecurityHeaders::POLICY, $none->headers->get(ContentSecurityHeaders::HEADER));
        $this->assertSame(ContentSecurityHeaders::POLICY, $looser->headers->get(ContentSecurityHeaders::HEADER), 'A policy an answer carries is replaced.');
        $this->assertSame(ContentSecurityHeaders::POLICY, $almost->headers->get(ContentSecurityHeaders::HEADER), 'Only the file\'s policy exactly is kept.');
        $this->assertSame(ContentSecurityHeaders::FILE_POLICY, $file->headers->get(ContentSecurityHeaders::HEADER));
        $this->assertSame("default-src 'none'; sandbox", ContentSecurityHeaders::FILE_POLICY);
        $this->get('/sessions/not-a-page-at-all')->assertHeader(ContentSecurityHeaders::HEADER, ContentSecurityHeaders::POLICY);
    }

    /**
     * The addresses of every link a press could follow on a page, in its order.
     *
     * @param  TestResponse<SymfonyResponse>  $page  The page.
     * @return list<string>
     */
    private static function links(TestResponse $page): array
    {
        $links = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR)->querySelectorAll('main a[href], header a[href], footer a[href]');

        return array_values(array_map(static fn (Element $link): string => (string) $link->getAttribute('href'), iterator_to_array($links)));
    }

    /**
     * The API's path of version 2's PDF.
     */
    private static function api(): string
    {
        return '/api/v1/documents/'.A::id('pelican').'/versions/2/pdf';
    }

    /**
     * The frontend's address of version 2's PDF.
     */
    private static function url(): string
    {
        return '/documents/'.A::id('pelican').'/versions/2/pdf';
    }

    /**
     * Assert that an answer is the file, with exactly the headers of a file that runs nothing, and with no
     * page policy.
     *
     * @param  TestResponse<SymfonyResponse>  $file  The answer.
     * @param  string  $type  The type it is given as.
     * @param  string  $disposition  The disposition it is given with.
     * @param  string  $bytes  Its bytes.
     */
    private static function assertServedAsFile(TestResponse $file, string $type, string $disposition = self::DISPOSITION, string $bytes = self::BYTES): void
    {
        $file->assertOk()
            ->assertHeader('Content-Type', $type)
            ->assertHeader('Content-Disposition', $disposition)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader(ContentSecurityHeaders::HEADER, "default-src 'none'; sandbox")
            ->assertHeader('Cache-Control', 'no-cache, private');
        self::assertSame([ContentSecurityHeaders::FILE_POLICY], $file->headers->all(strtolower(ContentSecurityHeaders::HEADER)), 'One policy, the file\'s, and no page policy.');
        self::assertSame($bytes, $file->getContent());
    }
}
