<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Agreements\ShowSignAgreement;
use App\Http\Controllers\Portal\Agreements\SignAgreement;
use App\Http\Controllers\Portal\Profile\ShowProfile;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Support\Portal\AgreementTick;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\VersionPdfs;

/**
 * The page of its own that signs an agreement, the liability waiver among them (docs/design.md AGR-1,
 * AGR-2, AGR-5, CNT-7), and its form: the whole text of the version the address names, drawn as that
 * version is drawn, as typed or with the marks, the line that says it is signed once and kept on
 * the profile, and the box ticked and the full name typed to sign it, the box required by the page and by
 * the form's handling; signing comes back to the session's panel it was opened from,
 * or to the profile, and opened in the modal over the profile closes into its card of agreements redrawn; a refusal comes back to the page in the server's words with the name typed; a person
 * who has signed is told so with the day and offered no form, unless a newer version asks them to sign
 * again by a day, when the form is drawn with both days; a newer version opens in its place, and one
 * published between the page and the press refuses the version drawn; a link sent before, naming a key,
 * and an agreement the server does not give, go to the profile with a notice; and a visitor is sent to
 * sign in.
 */
final class SignAgreementPageTest extends PortalTestCase
{
    /** The address of the page for version 3 of the agreement. */
    private const string PAGE = '/portal/agreements/liabilityWaiverxxxxxxx/versions/3';

    public function test_the_page_draws_the_whole_text_and_the_form_and_its_way_back_is_the_event_it_was_opened_from(): void
    {
        $this->signInAsMember();
        $session = A::id('event');
        $this->scriptText();

        $html = (string) $this->get(self::PAGE.'?session='.$session)->assertOk()->getContent();

        $this->assertInOrder($html, ['href="http://localhost/sessions/'.$session.'"', 'Back to the session', 'Liability waiver',
            'You sign it once. It is kept on your profile and counts for every class and event.',
            'You take part at your own &lt;b&gt;risk&lt;/b&gt;.</p>', 'Sign it at the foot.</p>',
            'action="http://localhost'.self::PAGE.'/signature"', 'name="session" value="'.$session.'"',
            'type="checkbox"', 'name="agreed" value="1"', 'data-testid="agreementTick" required', 'I have read this and I agree.', 'Full name', 'name="nameAsSigned"', '>Sign</button>']);
        $this->assertStringNotContainsString('Your name, as you sign it', $html);
        $this->assertStringNotContainsString('<script', $this->part($html, 'agreementSignForm'), 'The form needs no script.');
    }

    public function test_the_page_takes_the_title_of_the_version_and_opened_from_the_profile_goes_back_to_it(): void
    {
        $this->signInAsMember();
        $this->scriptText();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/agreements', 200, A::list([self::standing(false)]));

        $html = (string) $this->get(self::PAGE.'?session=not-an-event')->assertOk()->getContent();

        $this->assertInOrder($html, ['href="http://localhost/portal/profile"', 'Back to your profile', 'Liability waiver']);
        $this->assertStringNotContainsString('name="session"', $html, 'Only a session\'s id is carried.');
    }

    public function test_signing_sends_the_name_typed_and_the_version_drawn_once_and_comes_back_to_the_panel_it_was_opened_from(): void
    {
        $this->signInAsMember();
        $session = A::id('event');
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 201, self::signature());

        $this->post(self::PAGE.'/signature', ['idempotencyKey' => str_repeat('ab', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member', 'session' => $session])
            ->assertStatus(303)->assertRedirect('http://localhost/sessions/'.$session)->assertSessionHas('admin.done', SignAgreement::DONE);

        $call = $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures')[0];
        $this->assertSame(['documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'nameAsSigned' => 'Sample Member'], $call['body']);
        $this->assertSame(str_repeat('ab', 16), $call['headers']['Idempotency-Key'], 'A second press carries the same key, so it signs once.');
    }

    public function test_signing_from_the_profile_comes_back_to_the_profile(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 201, self::signature());

        $this->post(self::PAGE.'/signature', ['idempotencyKey' => str_repeat('cd', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member'])
            ->assertStatus(303)->assertRedirect('http://localhost/portal/profile');
    }

    public function test_signed_in_the_modal_over_the_profile_it_closes_and_the_card_of_agreements_is_redrawn(): void
    {
        $this->signInAsMember(self::agreementsIncluded([self::standing(false)]));
        $profile = (string) $this->get('/portal/profile')->assertOk()->getContent();
        $this->assertStringContainsString('href="/portal/agreements/liabilityWaiverxxxxxxx/versions/3" data-mh-modal data-mh-target="'.ShowProfile::AGREEMENTS.'">Sign it</a>', $profile);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 201, self::signature());

        $this->call('POST', self::PAGE.'/signature', ['idempotencyKey' => str_repeat('cd', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member'], [], [], InPlace::fromModal(url('/portal/profile')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/profile'));
        $this->drawAfresh();
        $this->signInAsMember(self::agreementsIncluded([self::standing(true)]));
        $html = (string) $this->get('/portal/profile', InPlace::read(ShowProfile::AGREEMENTS))->assertOk()->getContent();

        $this->assertStringNotContainsString('Sign it', InPlace::part($html, ShowProfile::AGREEMENTS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.e(SignAgreement::DONE).'</div>', $html);
    }

    public function test_opened_from_the_home_it_goes_back_there_and_signing_comes_back_home(): void
    {
        $this->signInAsMember();
        $this->scriptText();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/agreements', 200, A::list([self::standing(false)]));

        $html = (string) $this->get(self::PAGE.'?from=home')->assertOk()->getContent();

        $this->assertInOrder($html, ['href="http://localhost/portal"', 'Back to home', 'data-testid="agreementSignForm"', 'name="from" value="home"', '>Sign</button>']);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 201, self::signature());
        $this->post(self::PAGE.'/signature', ['idempotencyKey' => str_repeat('ab', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member', 'from' => 'home'])
            ->assertStatus(303)->assertRedirect('http://localhost/portal')->assertSessionHas('admin.done', SignAgreement::DONE);
    }

    public function test_a_refusal_comes_back_to_the_page_in_the_servers_words_with_the_name_typed(): void
    {
        $this->signInAsMember();
        $session = A::id('event');
        $words = 'A newer version of the agreement has been published. Read and sign that one.';
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 409, A::refusal('versionNotCurrent', $words));

        $this->from(self::PAGE.'?session='.$session)->post(self::PAGE.'/signature', ['idempotencyKey' => str_repeat('ef', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Typed Name', 'session' => $session])
            ->assertStatus(303)->assertRedirect('http://localhost'.self::PAGE.'?session='.$session);
        $this->scriptText();
        $html = (string) $this->get(self::PAGE.'?session='.$session)->assertOk()->getContent();

        $this->assertInOrder($html, ['data-testid="agreementSignForm"', e($words), 'checked', 'value="Typed Name"', '>Sign</button>']);
    }

    public function test_a_form_sent_without_the_box_ticked_signs_nothing_and_comes_back_with_the_name_typed(): void
    {
        $this->signInAsMember();
        $session = A::id('event');

        $this->from(self::PAGE.'?session='.$session)->post(self::PAGE.'/signature', ['idempotencyKey' => str_repeat('ef', 16), 'nameAsSigned' => 'Typed Name', 'session' => $session])
            ->assertStatus(303)->assertRedirect('http://localhost'.self::PAGE.'?session='.$session);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures'), 'Nothing is signed without the box ticked.');
        $this->scriptText();
        $html = (string) $this->get(self::PAGE.'?session='.$session)->assertOk()->getContent();

        $this->assertInOrder($html, ['data-testid="agreementSignForm"', AgreementTick::NOT_TICKED, 'is-invalid', 'aria-invalid="true"', 'Tick this box to sign.', 'value="Typed Name"', '>Sign</button>']);
        $this->assertSame(1, substr_count($html, 'Tick this box to sign.'), 'The box\'s own line is shown once.');
    }

    public function test_a_person_who_has_signed_is_told_so_with_the_day_and_offered_no_form(): void
    {
        $this->signInAsMember();
        $this->scriptText();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/agreements', 200, A::list([self::standing(true)]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('You signed it on 15 Jan 2030. It is kept on your profile.', $html);
        $this->assertStringNotContainsString('agreementSignForm', $html);
    }

    public function test_a_person_current_by_an_earlier_version_who_must_sign_again_by_a_day_is_drawn_the_form_with_both_days(): void
    {
        $this->signInAsMember();
        $this->scriptText();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/agreements', 200, A::list([['etag' => '"rffee30788fe8ce9e0ab8a0d842bc8207"', ...self::standing(true), 'signAgainBy' => '2030-02-01']]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertInOrder($html, ['You signed an earlier version on 15 Jan 2030. Sign this one by 1 Feb 2030.', 'You take part at your own', 'data-testid="agreementSignForm"', '>Sign</button>']);
        $this->assertStringNotContainsString('You sign it once.', $html);
        $this->assertStringNotContainsString('You signed it on', $html);
    }

    public function test_a_version_no_longer_current_opens_the_current_one_and_one_not_on_file_is_not_found(): void
    {
        $this->signInAsMember();
        $session = A::id('event');
        $this->scriptText(current: false);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/agreements', 200, A::list([['etag' => '"r6ce13a4052deb7dd7057d565ecf44faa"', ...self::standing(false), 'currentVersionNumber' => 4]]));

        $this->get(self::PAGE.'?session='.$session)->assertStatus(303)->assertRedirect('http://localhost/portal/agreements/liabilityWaiverxxxxxxx/versions/4?session='.$session);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('liabilityWaiver'), 200, A::agreement('liabilityWaiver', 3));
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/9', 404, A::refusal('notFound', 'There is no such version.'));
        $this->get('/portal/agreements/liabilityWaiverxxxxxxx/versions/9')->assertNotFound();
        $this->get('/portal/agreements/Not-a-key/versions/3')->assertNotFound();
    }

    public function test_a_version_kept_as_typed_is_drawn_as_typed_and_reads_no_mark(): void
    {
        $this->signInAsMember();
        $this->scriptText(body: "# not a heading\n- not a list\n*not emphasis*\n[not a link](https://example.org)");

        $text = $this->part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'agreementText');

        $this->assertInOrder($text, ['<p class=""># not a heading</p>', '<p class="">- not a list</p>', '<p class="">*not emphasis*</p>', '<p class="mb-0">[not a link](https://example.org)</p>']);
        foreach (['<h3', '<li>', '<em>', '<a '] as $mark) {
            $this->assertStringNotContainsString($mark, $text, 'Nothing typed is read as a mark.');
        }
    }

    public function test_a_version_drawn_with_the_marks_is_drawn_with_them(): void
    {
        $this->signInAsMember();
        $this->scriptText(body: "# Before you start\n- Wear eye protection\nRead *all* of it.", bodyFormat: 'marks');

        $text = $this->part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'agreementText');

        $this->assertInOrder($text, ['<h3 class="mt-3">Before you start</h3>', '<li>Wear eye protection</li>', 'Read <em>all</em> of it.']);
    }

    public function test_a_version_given_as_a_pdf_draws_its_title_size_and_link_directly_above_the_form_and_no_text(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('liabilityWaiver'), 200, A::agreement('liabilityWaiver', 3));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('liabilityWaiver').'/versions/3', 200, A::agreementVersion('liabilityWaiver', 3, '', 'pdf', [...VersionPdfs::fields(), 'title' => 'Pelican release']));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        VersionPdfs::assertDrawn($html, A::id('liabilityWaiver'), 3, 'Pelican release');
        $this->assertInOrder($html, ['data-testid="openVersionPdf"', 'data-testid="agreementSignForm"', 'name="agreed" value="1"', 'data-testid="agreementTick" required', 'I have read this and I agree.', 'name="nameAsSigned"', '>Sign</button>']);
        $this->assertSame(1, preg_match('#data-testid="openVersionPdf">[^<]*</a>\s*</div>\s*</div>\s*</section>\s*<form#', $html), 'The link stands directly above the form.');
    }

    public function test_a_link_sent_before_naming_a_key_goes_to_the_profile_with_the_notice(): void
    {
        $this->signInAsMember();

        $this->get('/portal/agreements/liabilityWaiver/versions/3')->assertStatus(303)->assertRedirect('http://localhost/portal/profile')->assertSessionHas('admin.done', ShowSignAgreement::MOVED);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/documents/liabilityWaiver'), 'A key is no id, so the server is not asked.');
        $this->assertSame('Agreement link moved', ShowSignAgreement::MOVED);
    }

    public function test_an_agreement_the_server_does_not_give_or_one_that_need_not_be_signed_goes_to_the_profile_with_the_notice(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('liabilityWaiver'), 404, A::refusal('notFound', 'There is no such document.'));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('liabilityWaiver'), 200, A::agreement('liabilityWaiver', 3, ['signing' => null]));

        $this->get(self::PAGE)->assertStatus(303)->assertRedirect('http://localhost/portal/profile')->assertSessionHas('admin.done', ShowSignAgreement::MOVED);
        $this->get(self::PAGE)->assertStatus(303)->assertRedirect('http://localhost/portal/profile')->assertSessionHas('admin.done', ShowSignAgreement::MOVED);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/documents/'.A::id('liabilityWaiver').'/versions/3'), 'No text is drawn of a document that need not be signed.');
    }

    public function test_a_version_replaced_between_the_page_and_the_press_signs_the_version_drawn_is_refused_and_the_page_opens_the_new_one(): void
    {
        $this->signInAsMember();
        $this->scriptText();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('liabilityWaiver'), 200, A::agreement('liabilityWaiver', 4));
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringContainsString('action="http://localhost'.self::PAGE.'/signature"', $html, 'The form names the version the page drew.');
        $words = 'A newer version of the agreement has been published. Read and sign that one.';
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 409, A::refusal('versionNotCurrent', $words));

        $this->from(self::PAGE)->post(self::PAGE.'/signature', ['idempotencyKey' => str_repeat('ab', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member'])
            ->assertStatus(303)->assertRedirect('http://localhost'.self::PAGE);

        $this->assertSame(['documentId' => A::id('liabilityWaiver'), 'versionNumber' => 3, 'nameAsSigned' => 'Sample Member'], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures')[0]['body']);
        $this->get(self::PAGE)->assertStatus(303)->assertRedirect('http://localhost/portal/agreements/'.A::id('liabilityWaiver').'/versions/4');
    }

    public function test_a_signature_of_a_document_that_no_longer_asks_one_sends_the_person_on_in_the_servers_words(): void
    {
        $this->signInAsMember();
        $session = A::id('event');
        $words = 'This is no longer asked of you. Nothing was signed.';
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 422, A::refusal('unknownReference', $words, ['documentId' => 'This agreement is no longer asked.']));

        $this->from(self::PAGE.'?session='.$session)->post(self::PAGE.'/signature', ['idempotencyKey' => str_repeat('ab', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member', 'session' => $session])
            ->assertStatus(303)->assertRedirect('http://localhost/sessions/'.$session)->assertSessionMissing('admin.done');

        $this->assertSame(['code' => 'unknownReference', 'message' => $words, 'fields' => []], session(AdminFeedback::REFUSAL), 'The words are a refusal of the page, naming no field.');
    }

    public function test_from_the_profile_a_document_that_no_longer_asks_one_is_drawn_there_as_a_refusal(): void
    {
        $this->signInAsMember(self::agreementsIncluded([]));
        $words = 'This is no longer asked of you. Nothing was signed.';
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 422, A::refusal('unknownReference', $words, ['documentId' => 'This agreement is no longer asked.']));

        $this->post(self::PAGE.'/signature', ['idempotencyKey' => str_repeat('ab', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member'])->assertRedirect('http://localhost/portal/profile');
        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<div class="alert alert-danger" role="alert" data-testid="refusal" data-code="unknownReference" data-mh-notice\s*>.*?'.preg_quote(e($words), '#').'#s', $html);
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_a_visitor_is_sent_to_sign_in_and_nothing_is_signed(): void
    {
        $this->get(self::PAGE)->assertRedirect();
        $this->post(self::PAGE.'/signature', ['nameAsSigned' => 'Sample Member'])->assertRedirect();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures'));
    }

    /**
     * Script the agreement as it stands and the text of version 3 of it.
     *
     * @param  bool  $current  Whether version 3 is the current version; where not, the agreement stands at 4.
     * @param  string  $body  The text of version 3.
     * @param  string  $bodyFormat  How version 3 is drawn.
     */
    private function scriptText(bool $current = true, string $body = "You take part at your own <b>risk</b>.\n\nSign it at the foot.", string $bodyFormat = 'plain'): void
    {
        $this->api->respond('GET', '/api/v1/documents/'.A::id('liabilityWaiver'), 200, A::agreement('liabilityWaiver', $current ? 3 : 4));
        if ($current) {
            $this->api->respond('GET', '/api/v1/documents/'.A::id('liabilityWaiver').'/versions/3', 200, A::agreementVersion('liabilityWaiver', 3, $body, $bodyFormat));
        }
    }

    /**
     * Where the person stands in the agreement, as listPersonAgreements answers it.
     *
     * @param  bool  $current  Whether they are current in it, by one signature.
     * @return array<string, mixed>
     */
    private static function standing(bool $current): array
    {
        return ['etag' => '"rd3f21a0d54237b74972990a3419076aa"', 'personId' => A::id('signedIn'), 'documentId' => 'liabilityWaiverxxxxxxx', 'title' => 'Liability waiver', 'currentVersionNumber' => 3, 'asked' => true, 'current' => $current, 'stillToSign' => $current ? [] : ['person'], 'signers' => ['person'], 'signAgainBy' => null, 'signatures' => $current ? [self::signature()] : []];
    }

    /**
     * A signature of version 3 of the agreement, as the server answers it.
     *
     * @return array<string, mixed>
     */
    private static function signature(): array
    {
        return ['id' => A::id('signature'), 'etag' => '"rae8e36513e6f35b690b328fe8502038a"', 'personId' => A::id('signedIn'), 'documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'guardianPersonId' => null, 'signer' => 'person', 'place' => 'portal', 'credentialType' => null, 'nameAsSigned' => 'Sample Member', 'signedAt' => A::MOMENT, 'voided' => false, 'hasScan' => false, 'counts' => true];
    }

    /**
     * Assert that the parts stand in the page in this order.
     *
     * @param  string  $html  The page.
     * @param  list<string>  $parts  What it holds, in order.
     */
    private function assertInOrder(string $html, array $parts): void
    {
        $at = 0;
        foreach ($parts as $part) {
            $found = strpos($html, $part, $at);
            $this->assertNotFalse($found, 'The page holds, in order: '.$part);
            $at = $found + strlen($part);
        }
    }

    /**
     * The element of the page that a test id marks, from its opening tag on.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The test id.
     */
    private function part(string $html, string $id): string
    {
        $start = strpos($html, 'data-testid="'.$id.'"');
        $this->assertNotFalse($start, 'The page holds '.$id.'.');
        $end = strpos($html, '</form>', $start);

        return substr($html, $start, $end === false ? null : $end - $start);
    }
}
