<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The kit's link to another site (docs/design.md CNT-7, `<x-external-link>` and `<x-open-link>`): the title
 * as the link, opening in a new tab with nothing of this page given to the other site, the host the
 * browser goes to and the words "opens in a new tab"; the slot where there is no address; and the title as
 * text, never a link, for an address that is not http or https with a host and no user name or password.
 * And a document's link (`<x-document-link>`): one given as a PDF downloads its file, with its type.
 */
final class KitExternalLinkTest extends TestCase
{
    public function test_a_link_is_its_title_opening_in_a_new_tab_with_its_host_and_the_words(): void
    {
        $html = (string) $this->blade('<x-external-link title="Laser slides" address="https://Slides.Example.org/deck?page=2#top" testid="slides" />');

        $this->assertStringContainsString('<a href="https://slides.example.org/deck?page=2#top" target="_blank" rel="noopener noreferrer" data-testid="slides">Laser slides</a>', $html);
        $this->assertStringContainsString('<span class="text-secondary small" data-testid="externalLinkHost">slides.example.org, opens in a new tab</span>', $html);
    }

    public function test_the_host_is_the_one_the_browser_goes_to_written_in_ascii(): void
    {
        $slash = (string) $this->blade('<x-external-link title="Notes" address="https://notes.example.org\\@other.example.org/page" />');
        $unicode = (string) $this->blade('<x-external-link title="Notes" address="https://bücher.example/a b" />');

        $this->assertStringContainsString('href="https://notes.example.org/@other.example.org/page"', $slash, 'A backslash is a slash to a browser.');
        $this->assertStringContainsString('>notes.example.org, opens in a new tab<', $slash);
        $this->assertStringContainsString('href="https://xn--bcher-kva.example/a%20b"', $unicode);
        $this->assertStringContainsString('>xn--bcher-kva.example, opens in a new tab<', $unicode);
    }

    public function test_with_no_address_it_draws_its_slot_or_the_title_as_text(): void
    {
        $slot = (string) $this->blade('<x-external-link title="Laser handout" :address="null"><a href="/portal/documents/handout">Laser handout</a></x-external-link>');
        $bare = trim((string) $this->blade('<x-external-link title="Laser handout" :address="null" />'));

        $this->assertSame('<a href="/portal/documents/handout">Laser handout</a>', trim($slot));
        $this->assertSame('Laser handout', $bare);
    }

    public function test_an_address_that_is_not_an_http_or_https_address_with_a_host_and_no_user_is_never_a_link(): void
    {
        foreach (['https://someone@example.org/x', 'https://someone:secret@example.org/x', 'javascript:alert(1)', 'mailto:someone@example.org', 'file:///etc/passwd', 'https://', 'not an address', 'ftp://example.org/x'] as $address) {
            $html = trim((string) $this->blade('<x-external-link title="Odd <b>link</b>" :address="$address"><a href="/portal/documents/odd">Odd</a></x-external-link>', ['address' => $address]));

            $this->assertSame('Odd &lt;b&gt;link&lt;/b&gt;', $html, $address.': the title is drawn as text, escaped.');
        }
    }

    public function test_a_links_own_page_draws_the_whole_address_as_text_and_open_link_by_the_same_rule(): void
    {
        $html = (string) $this->blade('<x-open-link :address="$address" />', ['address' => 'https://example.org/slides?x=1&y=2']);
        $refused = (string) $this->blade('<x-open-link address="https://someone@example.org/slides" />');

        $this->assertStringContainsString('<p class="text-break font-monospace" data-testid="linkAddress">https://example.org/slides?x=1&amp;y=2</p>', $html);
        $this->assertStringContainsString('<a class="btn btn-primary" href="https://example.org/slides?x=1&amp;y=2" target="_blank" rel="noopener noreferrer" data-testid="openLink">Open link</a>', $html);
        $this->assertStringContainsString('example.org, opens in a new tab', $html);
        $this->assertStringContainsString('https://someone@example.org/slides', $refused, 'The address is still shown as text.');
        $this->assertStringNotContainsString('data-testid="openLink"', $refused);
    }

    public function test_a_document_given_as_a_pdf_links_straight_to_its_file_to_download_and_any_other_draws_as_before(): void
    {
        $pdf = (string) $this->blade('<x-document-link title="Shop rules" :address="null" pdf="/documents/rules/versions/2/pdf" testid="rules"><a href="/portal/documents/rules">Shop rules</a></x-document-link>');
        $page = trim((string) $this->blade('<x-document-link title="Shop rules" :address="null" :pdf="null"><a href="/portal/documents/rules">Shop rules</a></x-document-link>'));
        $link = (string) $this->blade('<x-document-link title="Slides" address="https://slides.example.org/deck" :pdf="null" testid="slides" />');

        $this->assertMatchesRegularExpression('#<a href="/documents/rules/versions/2/pdf" data-testid="rules" download><svg aria-hidden="true"[^>]*icon-tabler-download.*?</svg>\s+Shop rules</a> <span class="text-secondary small" data-testid="downloadType">PDF</span>#s', $pdf);
        $this->assertStringNotContainsString('/portal/documents/rules', $pdf, 'Never the page that has no text.');
        $this->assertSame('<a href="/portal/documents/rules">Shop rules</a>', $page);
        $this->assertStringContainsString('<a href="https://slides.example.org/deck" target="_blank" rel="noopener noreferrer" data-testid="slides">Slides</a>', $link);
    }
}
