<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Agreements\ShowChildAgreement;
use App\Http\Controllers\Portal\Agreements\ShowSignAgreement;
use App\Http\Controllers\Portal\Profile\ShowChild;
use App\Http\Controllers\Portal\Profile\ShowProfile;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Support\Portal\AgreementTick;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\VersionPdfs;

/**
 * A person under 18's agreements in the portal (docs/design.md AGR-8, W-87), whose agreement takes their
 * own part and a parent or guardian's: the minor's own page says a parent or guardian signs it too and
 * takes their part, or says theirs is signed and offers nothing; their profile says who has signed; and a
 * guardian's page of their child lists the child's agreements with what is still to sign and Sign for
 * {child}, whose page signs the guardian's part for the child, and offers nothing where it is signed.
 * Opened from the child's registrations (`from=registrations`), that page and its signature come back to
 * them; with no word, or any other value, they come back to the child's page.
 */
final class MinorAgreementsTest extends PortalTestCase
{
    /** The address of the minor's own page for version 3 of the agreement. */
    private const string PAGE = '/portal/agreements/liabilityWaiverxxxxxxx/versions/3';

    public function test_a_minors_own_page_says_a_parent_or_guardian_signs_it_too_and_takes_their_part(): void
    {
        $this->signInAsMember();
        $this->scriptText();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/agreements', 200, A::list([self::standing($this->personId, ['person', 'guardian'], [])]));

        $this->get(self::PAGE)->assertOk()->assertSeeInOrder([ShowSignAgreement::GUARDIAN_TOO, 'Sign it at the foot.', '>Sign</button>'], false);
    }

    public function test_a_minor_whose_own_part_is_signed_is_told_so_and_offered_no_form(): void
    {
        $this->signInAsMember();
        $this->scriptText();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/agreements', 200, A::list([self::standing($this->personId, ['guardian'], [self::signature($this->personId, 'person', 'Sample Child')])]));

        $this->get(self::PAGE)->assertOk()->assertSee(ShowSignAgreement::OWN_SIGNED)->assertDontSee('>Sign</button>', false);
    }

    public function test_a_minors_profile_says_who_has_signed_and_offers_nothing_while_only_the_guardians_part_is_left(): void
    {
        $this->signInAsMember(['displayName' => 'Sample Child', ...self::agreementsIncluded([self::standing($this->personId, ['guardian'], [self::signature($this->personId, 'person', 'Sample Child')])])]);

        $line = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), ShowProfile::AGREEMENTS);

        $this->assertStringContainsString('Signed by Sample Child. A parent or guardian has not signed.', $line);
        $this->assertStringNotContainsString('Sign it</a>', $line);
    }

    public function test_a_guardians_page_of_their_child_lists_what_is_still_to_sign_and_offers_sign_for_the_child_only_where_their_part_is_left(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 200, A::list([
            ['etag' => '"r4bd67484c23826179ae580982a4ca1ba"', ...self::standing($child, ['guardian'], [self::signature($child, 'person', 'Sample Child')]), 'documentId' => 'liabilityWaiverxxxxxxx', 'title' => 'Liability waiver'],
            ['etag' => '"r2b58050d71205e284cd77a75f721c693"', ...self::standing($child, ['person'], [self::signature($child, 'guardian', 'Jane Sample')]), 'documentId' => 'toolRulesxxxxxxxxxxxxx', 'title' => 'Tool rules'],
        ]));

        $card = InPlace::part((string) $this->get('/portal/profile/children/'.$child)->assertOk()->getContent(), ShowChild::AGREEMENTS);

        $this->assertStringContainsString('Liability waiver:</span> Still to sign: a parent or guardian.', $card);
        $this->assertStringContainsString('Signed by Sample Child. A parent or guardian has not signed.', $card);
        $this->assertStringContainsString('Tool rules:</span> Still to sign: Sample Child.', $card);
        $this->assertStringContainsString('Signed by a parent or guardian, Jane Sample. Sample Child has not signed.', $card);
        $this->assertSame(1, substr_count($card, 'data-testid="signForChild"'), 'A part already signed offers nothing.');
        $this->assertStringContainsString('href="/portal/profile/children/'.$child.'/agreements/liabilityWaiverxxxxxxx/versions/3" data-mh-modal="" data-mh-target="'.ShowChild::AGREEMENTS.'"', $card);
        $this->assertStringContainsString('>Sign for Sample Child</a>', $card);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$child.'/agreements'), 'The agreements come with the record.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$child.'/certificationHoldings'), 'The certifications come with the record.');
    }

    public function test_a_guardians_page_of_their_child_says_the_day_an_agreement_no_longer_asked_was_signed_and_offers_no_sign(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 200, A::list([
            ['etag' => '"r337c9e9dc224a75618800cdff90121c4"', ...self::standing($child, [], [self::signature($child, 'person', 'Sample Child')]), 'asked' => false, 'current' => false, 'signAgainBy' => '2030-02-01'],
        ]));

        $card = InPlace::part((string) $this->get('/portal/profile/children/'.$child)->assertOk()->getContent(), ShowChild::AGREEMENTS);

        $this->assertStringContainsString('Liability waiver:</span> Signed on 15 Jan 2030.', $card);
        $this->assertStringNotContainsString('data-testid="signForChild"', $card);
        $this->assertStringNotContainsString('data-testid="minorSignedBy"', $card);
    }

    public function test_a_guardians_page_of_their_child_whose_agreements_the_read_does_not_offer_says_they_may_not_see_them(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'documents.agreement.view'));

        $card = InPlace::part((string) $this->get('/portal/profile/children/'.$child)->assertOk()->getContent(), ShowChild::AGREEMENTS);

        $this->assertStringContainsString('You do not have permission to see Sample Child\'s agreements.', $card);
        $this->assertStringNotContainsString('data-testid="signForChild"', $card);
    }

    public function test_sign_for_the_child_draws_the_text_and_the_guardians_part_and_signs_it_for_the_child_once(): void
    {
        $child = $this->signInAsGuardian();
        $this->scriptText();
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 200, A::list([self::standing($child, ['person', 'guardian'], [])]));
        $page = '/portal/profile/children/'.$child.'/agreements/liabilityWaiverxxxxxxx/versions/3';

        $this->get($page)->assertOk()->assertSeeInOrder(['Liability waiver', 'For Sample Child.', 'Sign it at the foot.', 'A parent or guardian signs', ShowChildAgreement::NAME_LABEL, '>Sign</button>'], false);

        $this->api->respond('POST', '/api/v1/people/'.$child.'/agreementSignatures', 201, self::signature($child, 'guardian', 'Jane Sample'));
        $this->call('POST', $page.'/signature', ['idempotencyKey' => str_repeat('ef', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Jane Sample'], [], [], InPlace::fromModal(url('/portal/profile/children/'.$child)))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/profile/children/'.$child));

        $call = $this->api->callsTo('POST', '/api/v1/people/'.$child.'/agreementSignatures')[0];
        $this->assertSame(['documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'nameAsSigned' => 'Jane Sample'], $call['body']);
        $this->assertSame(str_repeat('ef', 16), $call['headers']['Idempotency-Key']);
    }

    public function test_sign_for_the_child_where_the_guardians_part_is_signed_says_so_and_offers_no_form(): void
    {
        $child = $this->signInAsGuardian();
        $this->scriptText();
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 200, A::list([self::standing($child, ['person'], [self::signature($child, 'guardian', 'Jane Sample')])]));

        $this->get('/portal/profile/children/'.$child.'/agreements/liabilityWaiverxxxxxxx/versions/3')->assertOk()
            ->assertSee('Signed by a parent or guardian, Jane Sample. Sample Child has not signed.')->assertDontSee('>Sign</button>', false);
    }

    public function test_sign_for_the_child_draws_the_version_as_typed_and_reads_no_mark(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('liabilityWaiver'), 200, A::agreement('liabilityWaiver', 3));
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('liabilityWaiver').'/versions/3', 200, A::agreementVersion('liabilityWaiver', 3, "# not a heading\n- not a list\n*not emphasis*"));
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 200, A::list([self::standing($child, ['person', 'guardian'], [])]));

        $html = (string) $this->get('/portal/profile/children/'.$child.'/agreements/'.A::id('liabilityWaiver').'/versions/3')->assertOk()->getContent();

        $this->assertStringContainsString('<p class=""># not a heading</p>', $html);
        $this->assertStringContainsString('<p class="">- not a list</p>', $html);
        $this->assertStringContainsString('<p class="mb-0">*not emphasis*</p>', $html);
        $this->assertStringNotContainsString('<em>not emphasis</em>', $html);
    }

    public function test_sign_for_the_child_of_a_version_given_as_a_pdf_draws_its_title_size_and_link_above_the_guardians_part(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('liabilityWaiver'), 200, A::agreement('liabilityWaiver', 3));
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('liabilityWaiver').'/versions/3', 200, A::agreementVersion('liabilityWaiver', 3, '', 'pdf', [...VersionPdfs::fields(), 'title' => 'Pelican release']));
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 200, A::list([self::standing($child, ['person', 'guardian'], [])]));

        $html = (string) $this->get('/portal/profile/children/'.$child.'/agreements/'.A::id('liabilityWaiver').'/versions/3')->assertOk()->getContent();

        VersionPdfs::assertDrawn($html, A::id('liabilityWaiver'), 3, 'Pelican release');
        $this->assertGreaterThan(strpos($html, 'data-testid="openVersionPdf"'), strpos($html, 'data-testid="childAgreementSignForm"'), 'The guardian\'s part stands under the link.');
    }

    public function test_a_link_sent_before_to_sign_for_the_child_goes_to_the_childs_page_with_the_notice(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('liabilityWaiver'), 404, A::refusal('notFound', 'There is no such document.'));

        $this->get('/portal/profile/children/'.$child.'/agreements/liabilityWaiver/versions/3')->assertStatus(303)
            ->assertRedirect('http://localhost/portal/profile/children/'.$child)->assertSessionHas('admin.done', ShowSignAgreement::MOVED);
        $this->get('/portal/profile/children/'.$child.'/agreements/'.A::id('liabilityWaiver').'/versions/3')->assertStatus(303)
            ->assertRedirect('http://localhost/portal/profile/children/'.$child)->assertSessionHas('admin.done', ShowSignAgreement::MOVED);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/documents/liabilityWaiver'), 'A key is no id, so the server is not asked.');
    }

    public function test_signing_for_the_child_a_document_that_no_longer_asks_one_goes_on_to_the_childs_page_in_the_servers_words(): void
    {
        $child = $this->signInAsGuardian();
        $words = 'This is no longer asked. Nothing was signed.';
        $this->api->respond('POST', '/api/v1/people/'.$child.'/agreementSignatures', 422, A::refusal('unknownReference', $words, ['documentId' => 'This agreement is no longer asked.']));

        $this->post('/portal/profile/children/'.$child.'/agreements/'.A::id('liabilityWaiver').'/versions/3/signature', ['idempotencyKey' => str_repeat('ef', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Jane Sample'])
            ->assertStatus(303)->assertRedirect('http://localhost/portal/profile/children/'.$child)->assertSessionMissing('admin.done');
        $this->assertSame($words, session(AdminFeedback::REFUSAL)['message'] ?? null);
    }

    public function test_sign_for_the_child_opened_from_their_registrations_leads_back_to_them_and_keeps_the_word_in_its_form(): void
    {
        $child = $this->signInAsGuardian();
        $this->scriptText();
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 200, A::list([self::standing($child, ['person', 'guardian'], [])]));

        $this->get('/portal/profile/children/'.$child.'/agreements/liabilityWaiverxxxxxxx/versions/3?from=registrations')->assertOk()
            ->assertSee('<a class="mh-page-header__back" href="http://localhost/portal/profile/children/'.$child.'/registrations">', false)
            ->assertSee("Sample Child's registrations")
            ->assertSee('<input type="hidden" name="from" value="registrations">', false);
    }

    public function test_signing_for_the_child_from_their_registrations_lands_on_them_with_the_notice(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->respond('POST', '/api/v1/people/'.$child.'/agreementSignatures', 201, self::signature($child, 'guardian', 'Jane Sample'));

        $this->post('/portal/profile/children/'.$child.'/agreements/'.A::id('liabilityWaiver').'/versions/3/signature', ['idempotencyKey' => str_repeat('ef', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Jane Sample', 'from' => 'registrations'])
            ->assertStatus(303)->assertRedirect('http://localhost/portal/profile/children/'.$child.'/registrations')->assertSessionHas('admin.done', 'Agreement signed');
    }

    public function test_signing_for_the_child_from_their_registrations_a_document_no_longer_asked_lands_on_them(): void
    {
        $child = $this->signInAsGuardian();
        $words = 'This is no longer asked. Nothing was signed.';
        $this->api->respond('POST', '/api/v1/people/'.$child.'/agreementSignatures', 422, A::refusal('unknownReference', $words, ['documentId' => 'This agreement is no longer asked.']));

        $this->post('/portal/profile/children/'.$child.'/agreements/'.A::id('liabilityWaiver').'/versions/3/signature', ['idempotencyKey' => str_repeat('ef', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Jane Sample', 'from' => 'registrations'])
            ->assertStatus(303)->assertRedirect('http://localhost/portal/profile/children/'.$child.'/registrations');
        $this->assertSame($words, session(AdminFeedback::REFUSAL)['message'] ?? null);
    }

    public function test_a_refusal_of_sign_for_the_child_from_their_registrations_comes_back_to_the_page_with_the_word(): void
    {
        $child = $this->signInAsGuardian();

        $this->post('/portal/profile/children/'.$child.'/agreements/'.A::id('liabilityWaiver').'/versions/3/signature', ['idempotencyKey' => str_repeat('ef', 16), 'nameAsSigned' => 'Jane Sample', 'from' => 'registrations'])
            ->assertStatus(303)->assertRedirect('http://localhost/portal/profile/children/'.$child.'/agreements/'.A::id('liabilityWaiver').'/versions/3?from=registrations');
    }

    public function test_sign_for_the_child_ignores_any_other_way_back_and_comes_back_to_the_childs_page(): void
    {
        $child = $this->signInAsGuardian();
        $this->scriptText();
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 200, A::list([self::standing($child, ['person', 'guardian'], [])]));
        $page = '/portal/profile/children/'.$child.'/agreements/liabilityWaiverxxxxxxx/versions/3';

        foreach (['home', 'Registrations', 'https://elsewhere.example/portal', '/portal/profile/children/'.$child.'/registrations'] as $from) {
            $html = (string) $this->get($page.'?from='.urlencode($from))->assertOk()
                ->assertSee('<a class="mh-page-header__back" href="http://localhost/portal/profile/children/'.$child.'">', false)->getContent();
            $this->assertStringNotContainsString('name="from"', $html);
            $this->assertStringNotContainsString('elsewhere.example', $html);

            $this->api->respond('POST', '/api/v1/people/'.$child.'/agreementSignatures', 201, self::signature($child, 'guardian', 'Jane Sample'));
            $this->post($page.'/signature', ['idempotencyKey' => str_repeat('ef', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Jane Sample', 'from' => $from])
                ->assertStatus(303)->assertRedirect('http://localhost/portal/profile/children/'.$child);
        }
    }

    public function test_a_person_who_is_not_their_child_is_refused_and_the_api_is_not_asked(): void
    {
        $this->signInAsGuardian();
        $other = A::id('notTheirChild');

        $this->get('/portal/profile/children/'.$other.'/agreements/liabilityWaiverxxxxxxx/versions/3')->assertForbidden();
        $this->post('/portal/profile/children/'.$other.'/agreements/liabilityWaiverxxxxxxx/versions/3/signature', [AgreementTick::FIELD => '1', 'nameAsSigned' => 'Jane Sample'])->assertForbidden();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$other.'/agreementSignatures'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$other.'/agreements'));
    }

    /**
     * Sign in a guardian of one child, Sample Child, whose record the API answers on every read.
     *
     * @return string The child's id.
     */
    private function signInAsGuardian(): string
    {
        $child = A::id('child');
        $this->signInAsMember(['guardianOf' => [['id' => $child, 'etag' => '"rdac4dff242f35a5c52dcad9ddceaf8d9"', 'name' => 'Sample Child']]]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['guardianOf' => [['id' => $child, 'etag' => '"rdac4dff242f35a5c52dcad9ddceaf8d9"', 'name' => 'Sample Child']]]));
        $this->api->fallback('GET', '/api/v1/people/'.$child, 200, self::personResponse($child, ['displayName' => 'Sample Child']));
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/certificationHoldings', 200, A::list([]));

        return $child;
    }

    /**
     * Script the agreement, standing at version 3, and the text of version 3.
     */
    private function scriptText(): void
    {
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('liabilityWaiver'), 200, A::agreement('liabilityWaiver', 3));
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('liabilityWaiver').'/versions/3', 200, A::agreementVersion('liabilityWaiver', 3, "You take part at your own risk.\n\nSign it at the foot."));
    }

    /**
     * Where a person under 18 stands in the agreement, as listPersonAgreements answers it.
     *
     * @param  string  $personId  The person.
     * @param  list<string>  $stillToSign  The parts still to sign.
     * @param  list<array<string, mixed>>  $signatures  Their signatures, the newest first.
     * @return array<string, mixed>
     */
    private static function standing(string $personId, array $stillToSign, array $signatures): array
    {
        return ['etag' => '"r0e16ebd961c9fee4cdb43a4e0bed1fc8"', 'personId' => $personId, 'documentId' => 'liabilityWaiverxxxxxxx', 'title' => 'Liability waiver', 'currentVersionNumber' => 3, 'asked' => true, 'current' => $stillToSign === [],
            'signers' => ['person', 'guardian'], 'stillToSign' => $stillToSign, 'signAgainBy' => null, 'signatures' => $signatures];
    }

    /**
     * A signature of version 3 of the agreement, as the server answers it.
     *
     * @param  string  $personId  Whom it is for.
     * @param  string  $signer  Whose part: `person` or `guardian`.
     * @param  string  $name  The name signed with.
     * @return array<string, mixed>
     */
    private static function signature(string $personId, string $signer, string $name): array
    {
        return ['id' => A::id('signature'.$signer), 'etag' => '"r6007df54b16d83892912fc906d89158e"', 'personId' => $personId, 'documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'guardianPersonId' => $signer === 'guardian' ? A::id('guardian') : null,
            'signer' => $signer, 'place' => 'portal', 'credentialType' => null, 'nameAsSigned' => $name, 'signedAt' => A::MOMENT, 'voided' => false, 'counts' => true, 'hasScan' => false];
    }
}
