<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\VersionPdfs;

/**
 * The page that reads an agreement the person signed, opened from their profile (docs/design.md POR-9,
 * AGR-2, D297), with the client faked: the text of the version they signed, an earlier one included, with
 * the version, when and the name they signed with, and no form; a guardian's signature and a voided one
 * said as such; a signature that is not the person's own, or a version the server does not have, is not
 * found; a refusal of the list is drawn in the server's words; and a visitor is sent to sign in.
 */
final class SignedAgreementPageTest extends PortalTestCase
{
    public function test_the_page_shows_the_text_of_an_earlier_version_signed_with_when_and_the_name_and_no_form(): void
    {
        $this->signInAsMember();
        $this->standing([self::signature('newer', 3), self::signature('older', 1)]);
        $this->version(1, "You take part at your own <b>risk</b>.\n\nThe first version.");

        $page = $this->get('/portal/profile/agreements/'.A::id('older'));

        self::assertPortalPage($page);
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['href="http://localhost/portal/profile"', 'Liability waiver', 'Version', '>1<', 'Signed', '15 Jan 2030 at ', 'Signed as', 'Sample Member',
            'You take part at your own &lt;b&gt;risk&lt;/b&gt;.</p>', 'The first version.</p>'], false);
        $this->assertStringNotContainsString('<form', $this->main($html), 'The page signs nothing.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/1'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3'), 'Only the version signed is read.');
    }

    public function test_a_version_signed_is_drawn_as_it_was_drawn_as_typed_or_with_the_marks(): void
    {
        $this->signInAsMember();
        $this->standing([self::signature('older', 1), self::signature('newer', 3)]);
        $this->version(1, "# not a heading\n- not a list\n*not emphasis*");
        $this->version(3, "# A heading\n- An item\n*emphasis*", 'marks');

        $plain = $this->main((string) $this->get('/portal/profile/agreements/'.A::id('older'))->assertOk()->getContent());
        $marks = $this->main((string) $this->get('/portal/profile/agreements/'.A::id('newer'))->assertOk()->getContent());

        $this->assertStringContainsString('<p class=""># not a heading</p>', $plain);
        $this->assertStringContainsString('<p class="">- not a list</p>', $plain);
        $this->assertStringContainsString('<p class="mb-0">*not emphasis*</p>', $plain);
        foreach (['<h3', '<li>', '<em>'] as $mark) {
            $this->assertStringNotContainsString($mark, $plain, 'A version kept as typed reads no mark.');
        }
        $this->assertStringContainsString('<h3 class="mt-3">A heading</h3>', $marks);
        $this->assertStringContainsString('<li>An item</li>', $marks);
        $this->assertStringContainsString('<em>emphasis</em>', $marks);
    }

    public function test_a_version_signed_given_as_a_pdf_draws_its_title_size_and_link_and_no_form(): void
    {
        $this->signInAsMember();
        $this->standing([self::signature('older', 1)]);
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/1', 200, A::agreementVersion('liabilityWaiver', 1, '', 'pdf', [...VersionPdfs::fields(), 'title' => 'Pelican release']));

        $main = $this->main((string) $this->get('/portal/profile/agreements/'.A::id('older'))->assertOk()->getContent());

        VersionPdfs::assertDrawn($main, A::id('liabilityWaiver'), 1, 'Pelican release');
        $this->assertStringNotContainsString('<form', $main, 'The page signs nothing.');
    }

    public function test_a_version_signed_draws_its_own_files_through_the_version(): void
    {
        $this->signInAsMember();
        $this->standing([self::signature('older', 1)]);
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/1', 200, A::agreementVersion('liabilityWaiver', 1, '![the bench](file:'.A::id('benchFile').")\n", 'markdown', [
            'files' => [['id' => A::id('benchFile'), 'name' => 'bench.png', 'type' => 'png', 'sizeBytes' => 900]],
        ]));

        $main = $this->main((string) $this->get('/portal/profile/agreements/'.A::id('older'))->assertOk()->getContent());

        $this->assertStringContainsString('<img class="img-fluid rounded" src="/documents/'.A::id('liabilityWaiver').'/versions/1/files/'.A::id('benchFile').'" alt="the bench">', $main, 'The picture is drawn as the version held it.');
    }

    public function test_a_guardians_signature_and_a_voided_one_are_said_as_such(): void
    {
        $this->signInAsMember();
        $this->standing([[...self::signature('forChild', 2), 'guardianPersonId' => A::id('guardian'), 'signer' => 'guardian', 'nameAsSigned' => 'Sample Guardian', 'voided' => true, 'counts' => false]]);
        $this->version(2, 'The text.');

        $this->get('/portal/profile/agreements/'.A::id('forChild'))->assertOk()
            ->assertSeeInOrder(['Signed for you by your guardian as', 'Sample Guardian', 'Not counted: signed before the email address was confirmed.']);
    }

    public function test_a_signature_not_among_the_persons_own_and_a_version_not_on_file_are_not_found(): void
    {
        $this->signInAsMember();
        $this->standing([self::signature('mine', 2)]);
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/2', 404, A::refusal('notFound', 'There is no such version.'));

        $this->get('/portal/profile/agreements/'.A::id('someoneElses'))->assertNotFound();
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/2'), 'Nothing is read for a signature that is not theirs.');
        $this->get('/portal/profile/agreements/'.A::id('mine'))->assertNotFound();
    }

    public function test_a_refusal_of_the_list_is_drawn_in_the_servers_words(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/agreements', 403, A::refusal('scopeExcludes', 'This sign-in cannot read your agreements.'));

        $page = $this->get('/portal/profile/agreements/'.A::id('mine'));

        self::assertPortalPage($page, 403);
        $page->assertSeeText('This sign-in cannot read your agreements.');
    }

    public function test_a_visitor_is_sent_to_sign_in(): void
    {
        $this->get('/portal/profile/agreements/'.A::id('mine'))->assertRedirect();
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/2'));
    }

    /**
     * Answer the person's agreements: the agreement, with these signatures of it.
     *
     * @param  list<array<string, mixed>>  $signatures  The signatures, newest first.
     */
    private function standing(array $signatures): void
    {
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/agreements', 200, A::list([[
            'etag' => '"rd7af7905474e96e08df24a5a8b5a31dc"',
            'personId' => $this->personId, 'documentId' => 'liabilityWaiverxxxxxxx', 'title' => 'Liability waiver', 'currentVersionNumber' => 3, 'asked' => true, 'current' => true, 'stillToSign' => [], 'signers' => ['person'], 'signAgainBy' => null, 'signatures' => $signatures,
        ]]));
    }

    /**
     * Answer one version of the agreement.
     *
     * @param  int  $number  Its number.
     * @param  string  $text  Its text.
     * @param  string  $format  How it is drawn: `plain`, as typed, or `marks`.
     */
    private function version(int $number, string $text, string $format = 'plain'): void
    {
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/'.$number, 200, A::agreementVersion('liabilityWaiver', $number, $text, $format));
    }

    /**
     * A signature of the agreement by the person, as the server answers it.
     *
     * @param  string  $word  A word its id is made from.
     * @param  int  $versionNumber  The version it signed.
     * @return array<string, mixed>
     */
    private static function signature(string $word, int $versionNumber): array
    {
        return ['id' => A::id($word), 'etag' => '"r7961e9c11cf96e32ec826c9bbab70206"', 'personId' => A::id('signedIn'), 'documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => $versionNumber, 'guardianPersonId' => null, 'signer' => 'person', 'place' => 'portal', 'credentialType' => null, 'nameAsSigned' => 'Sample Member', 'signedAt' => A::MOMENT, 'voided' => false, 'hasScan' => false, 'counts' => true];
    }

    /**
     * The page's main part, without the shell's own forms.
     *
     * @param  string  $html  The page.
     */
    private function main(string $html): string
    {
        $start = strpos($html, '<main');
        $end = strpos($html, '</main>');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }
}
