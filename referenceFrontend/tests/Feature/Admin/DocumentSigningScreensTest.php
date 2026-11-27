<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Documents\DocumentForm;
use App\Http\Controllers\Admin\Documents\ListDocuments;
use App\Http\Controllers\Admin\Documents\ShowDocument;
use App\Http\Middleware\AnswerModal;
use App\Support\Admin\AdminMenuGroup;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * Agreements on the documents' screens (docs/design.md CNT-7, AGR-1, AGR-3, MEM-4), with the client faked:
 * the one menu entry, Documents, and no Agreements; each old agreements' address a permanent redirect to
 * the documents that must be signed; the list's column and filter Signing; a document's Signing card in its
 * three states, its form for each term, its refusals, and Stop requiring signing with its refusal; an
 * agreement's Text card, which publishes its next version with and without asking everyone to sign again;
 * its Change and Add file drawn disabled with their reason; the Versions tab's column and a version's line
 * and text, each drawn as that version is drawn; and the press an admin who manages agreements and not
 * documents cannot use, drawn disabled with its reason.
 */
final class DocumentSigningScreensTest extends AdminScreenTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // A document's page lists its versions under its overview, read with it: none here unless a test says.
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('release').'/versions', 200, A::list([]));
    }

    /** The permissions of a person who looks after documents and agreements. */
    private const array MANAGER = ['messages.document.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create', 'messages.documentSigning.delete', 'messages.documentSigning.edit'];

    /** The version tag of the agreement as the API answers it. */
    private const string TAG = '"r0816ef06efab0c34788a2cb5c38ef3b8"';

    /** The document's tag after a save, which a part redrawn carries. */
    private const string NEWER = '"r0000000000000000000000000000beef"';

    /**
     * A document as the API gives it, the agreement by default: for everyone, with no file, signed.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function document(array $fields = []): array
    {
        return ['id' => A::id('releasexxxxxxxxxxxxxxx'), 'etag' => '"r0816ef06efab0c34788a2cb5c38ef3b8"', 'title' => 'Sample liability waiver', 'body' => "You take part at your own risk.\n- not a list\n", 'bodyFormat' => 'plain', 'pdf' => null,
            'audience' => null, 'inMenu' => false, 'signing' => ['holdsMembershipsFrom' => '2030-02-01', 'signatureLifetimeDays' => 365], 'version' => 3, 'changedAt' => A::MOMENT,
            'retiredAt' => null, 'linkAddress' => null, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true], 'audienceInUse' => true, 'files' => [], ...$fields];
    }

    /**
     * A row of the list of every document.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  ?array<string, mixed>  $signing  Its terms; null for one that need not be signed.
     * @return array<string, mixed>
     */
    private static function heading(string $word, string $title, ?array $signing): array
    {
        return ['id' => A::id($word), 'etag' => '"rdf045e42079d4d5d7987a94c99e66107"', 'title' => $title, 'audience' => null, 'audienceInUse' => true, 'inMenu' => false, 'signing' => $signing, 'version' => 1, 'changedAt' => A::MOMENT, 'retiredAt' => null,
            'linkAddress' => null, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true]];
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
        return ['etag' => '"r21f852fcdfd6f22a3696313ea7de909f"', 'documentId' => A::id('releasexxxxxxxxxxxxxxx'), 'number' => $number, 'title' => 'Sample liability waiver', 'body' => "You take part at your own risk.\n", 'bodyFormat' => 'plain', 'linkAddress' => null, 'pdf' => null,
            'files' => [], 'madeByPersonId' => A::id('writer'), 'signAgainBy' => null, 'createdAt' => A::MOMENT, ...$fields];
    }

    /** The agreement's page. */
    private static function page(): string
    {
        return '/admin/documents/'.A::id('releasexxxxxxxxxxxxxxx');
    }

    public function test_the_menu_has_documents_and_no_agreements_for_a_person_who_manages_agreements_alone(): void
    {
        $this->signInHolding(['messages.documentSigning.delete', 'messages.documentSigning.edit']);
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([self::heading('releasexxxxxxxxxxxxxxx', 'Sample liability waiver', ['holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null])]));

        $page = $this->get('/admin/documents');

        self::assertAdminPage($page);
        self::assertMenuEntryIn($page, 'Documents', AdminMenuGroup::SetUp->label());
        self::assertMenuOffers($page, 'Documents');
        $this->assertStringNotContainsString('>Agreements<', (string) $page->getContent());
        $page->assertSee('Sample liability waiver');
    }

    public function test_each_old_agreements_address_answers_a_permanent_redirect_to_the_documents_that_must_be_signed(): void
    {
        foreach (['/admin/agreements', '/admin/agreements/new', '/admin/agreements/liabilityWaiver/change', '/admin/agreements/liabilityWaiver/versions/new', '/admin/agreements/liabilityWaiver/versions/2'] as $old) {
            $this->get($old)->assertStatus(301)->assertRedirect('/admin/documents?signing=true');
        }
    }

    public function test_the_list_says_which_documents_must_be_signed_and_its_filter_sends_signing_and_is_redrawn_in_place(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([
            self::heading('rulesxxxxxxxxxxxxxxxxx', 'Sample shop rules', null),
            self::heading('releasexxxxxxxxxxxxxxx', 'Sample liability waiver', ['holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null]),
        ]));
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([self::heading('releasexxxxxxxxxxxxxxx', 'Sample liability waiver', ['holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null])]));
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([self::heading('rulesxxxxxxxxxxxxxxxxx', 'Sample shop rules', null)]));

        $page = $this->get('/admin/documents');
        $signed = (string) $this->get('/admin/documents?signing=true', InPlace::read('listBar listResults'))->assertOk()->getContent();
        $this->get('/admin/documents?signing=false')->assertOk();

        $page->assertSeeInOrder(['Title', 'Who can read it', 'In the menu', 'Signing', 'Version', 'Last updated', 'Status']);
        $page->assertSeeInOrder(['Signing', 'Any', 'Must be signed', 'Need not be signed']);
        $html = (string) $page->getContent();
        $this->assertSame(1, substr_count($html, 'data-testid="pageSigning" data-label="Signing">Must be signed</td>'));
        $this->assertSame(1, substr_count($html, 'data-testid="pageSigning" data-label="Signing"></td>'));
        $this->assertStringContainsString('Sample liability waiver', InPlace::part($signed, 'listResults'));
        $this->assertStringNotContainsString('Sample shop rules', InPlace::part($signed, 'listResults'));
        $this->assertSame([['returnTotalSize' => 'true'], ['signing' => 'true', 'returnTotalSize' => 'true'], ['signing' => 'false', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/documents'), 'query'));
    }

    public function test_a_document_that_need_not_be_signed_offers_require_signing_on_its_signing_card(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['signing' => null, 'bodyFormat' => 'marks', 'body' => "# Rules\n- one\n"]));

        $html = (string) $this->get(self::page())->assertOk()->getContent();

        $card = InPlace::part($html, ShowDocument::SIGNING_CARD);
        $this->assertStringContainsString('Not signed.', $card);
        $this->assertStringContainsString('href="'.url(self::page().'/signing').'" data-mh-modal data-mh-target="'.ShowDocument::SIGNING.'" data-testid="changeSigning">Require signing</a>', $html);
        $this->assertStringNotContainsString('Stop requiring signing', $card);
        $this->assertStringContainsString('>Edit</a>', InPlace::part($html, 'documentText'));
        $this->assertStringContainsString('<li>one</li>', InPlace::part($html, 'documentText'), 'A document drawn with the marks draws its list.');
        $this->assertStringNotContainsString(ShowDocument::READ_BY_EVERYONE, $html);
    }

    public function test_an_agreement_says_its_terms_and_draws_its_text_as_typed_with_its_change_and_add_file_disabled_and_why(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());

        $page = $this->get(self::page());
        $html = (string) $page->assertOk()->getContent();

        $card = InPlace::part($html, ShowDocument::SIGNING_CARD);
        $this->assertStringContainsString('Must be signed.', $card);
        $this->assertStringContainsString('Holds a membership until it is signed, from 1 Feb 2030.', $card);
        $this->assertStringContainsString('A signature counts for 365 days.', $card);
        $this->assertStringContainsString('>Edit signing</a>', $card);
        $this->assertStringContainsString('Stop requiring signing?', $card);
        $this->assertStringContainsString('It is no longer an agreement. Nothing anyone signed is changed.', $card);
        $this->assertStringContainsString('Stop requiring it', $card);
        $text = InPlace::part($html, 'documentText');
        $this->assertStringContainsString('data-testid="editPage">Publish version 4</a>', $text);
        $this->assertStringContainsString('<p class="mb-0">- not a list</p>', $text, 'A version kept as typed reads no mark.');
        $this->assertStringNotContainsString('<li>', $text);
        $audience = InPlace::part($html, 'documentAudience');
        $this->assertStringContainsString('data-testid="audience">Everyone.</p>', $audience);
        $this->assertStringNotContainsString('<a ', $audience, 'Who can read it is set in Edit, where an agreement draws it disabled.');
        InPlace::assertDisabledIn(InPlace::part($html, 'documentFiles'), 'addFile', ShowDocument::NO_FILES);
        $this->assertStringContainsString(ShowDocument::NO_FILES, InPlace::part($html, 'documentFiles'));
    }

    public function test_one_holding_no_membership_whose_signatures_never_run_out_says_so(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['signing' => ['holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null]]));

        $card = InPlace::part((string) $this->get(self::page())->getContent(), ShowDocument::SIGNING_CARD);

        $this->assertStringContainsString('Holds no membership.', $card);
        $this->assertStringContainsString('A signature never runs out.', $card);
    }

    public function test_a_deleted_agreement_draws_its_signing_card_state_alone(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['retiredAt' => A::MOMENT]));

        $card = InPlace::part((string) $this->get(self::page())->getContent(), ShowDocument::SIGNING_CARD);

        $this->assertStringContainsString('Must be signed.', $card);
        $this->assertStringNotContainsString('data-testid="changeSigning"', $card);
        $this->assertStringNotContainsString('data-testid="clearSigning"', $card);
    }

    public function test_a_person_who_may_not_manage_agreements_is_shown_each_signing_press_disabled(): void
    {
        $this->signInHolding(['messages.document.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create']);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false]]));

        $html = (string) $this->get(self::page())->assertOk()->getContent();

        $card = InPlace::part($html, ShowDocument::SIGNING_CARD);
        InPlace::assertDisabledIn($card, 'changeSigning');
        InPlace::assertDisabledIn($card, 'clearSigning');
        InPlace::assertDisabledIn(InPlace::part($html, 'documentText'), 'editPage');
        $this->assertControlsDisabledNotLeftOut(self::page(), [PermissionKey::MessagesDocumentView], function (): void {
            $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());
        });
        $this->assertControlsDisabledNotLeftOut(self::page(), [PermissionKey::MessagesDocumentView], function (): void {
            $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['signing' => null]));
        });
    }

    public function test_an_admin_who_manages_agreements_and_not_documents_is_shown_create_document_disabled_and_why(): void
    {
        $this->signInHolding(['messages.documentSigning.delete', 'messages.documentSigning.edit']);
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([]));

        $page = $this->get('/admin/documents');

        InPlace::assertDisabledIn((string) $page->getContent(), 'createPage', ListDocuments::AGREEMENTS_ONLY);
    }

    public function test_require_signing_starts_unticked_with_no_chosen_and_sends_the_terms_with_the_tag_drawn_and_redraws_every_card(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url(self::page());
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['signing' => null]));
        $this->api->answer('PUT', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/signing', 200, self::document(['signing' => ['holdsMembershipsFrom' => '2030-02-01', 'signatureLifetimeDays' => 30]]));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['signing' => ['holdsMembershipsFrom' => '2030-02-01', 'signatureLifetimeDays' => 30]]));

        $form = $this->get(self::page().'/signing');
        $this->call('PUT', self::page().'/signing', ['holdsMemberships' => '1', 'signaturesExpire' => 'yes', 'signatureLifetimeDays' => '30', 'etag' => self::TAG], [], [], InPlace::fromModal($shown))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $shown);
        $html = (string) $this->get($shown, InPlace::read(ShowDocument::SIGNING))->assertOk()->getContent();

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Require signing', 'Hold a membership until it is signed', 'Do signatures expire?', 'Save']);
        $this->assertMatchesRegularExpression('/name="holdsMemberships" value="1"(?![^>]*checked)[^>]*aria-describedby/', (string) $form->getContent(), 'The tick starts unticked.');
        $form->assertSee('name="signaturesExpire" value="no" checked', false)->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $this->assertSame(['holdsMemberships' => true, 'signatureLifetimeDays' => 30], $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/signing')[0]['body']);
        $this->assertSame(self::TAG, $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/signing')[0]['headers']['If-Match'] ?? null, 'The terms go with the tag the form was drawn with.');
        $parts = InPlace::parts($html, ShowDocument::SIGNING);
        $this->assertStringContainsString('A signature counts for 30 days.', $parts[ShowDocument::SIGNING_CARD]);
        $this->assertStringContainsString('Publish version 4', $parts['documentText']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Sample liability waiver must be signed.</div>', $html);
    }

    public function test_change_signing_starts_from_the_terms_it_has_and_signatures_that_never_expire_send_none(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());
        $this->api->answer('PUT', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/signing', 200, self::document(['signing' => ['holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null]]));

        $form = $this->get(self::page().'/signing');
        $this->put(self::page().'/signing', ['signaturesExpire' => 'no', 'signatureLifetimeDays' => '365', 'etag' => self::TAG])->assertRedirect(self::page());

        $form->assertSeeInOrder(['Edit signing', 'Hold a membership until it is signed']);
        $form->assertSee('name="holdsMemberships" value="1" checked', false)->assertSee('name="signaturesExpire" value="yes" checked', false)->assertSee('value="365"', false);
        $this->assertSame(['holdsMemberships' => false, 'signatureLifetimeDays' => null], $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/signing')[0]['body']);
    }

    public function test_a_yes_with_no_number_of_days_sends_nothing_and_is_answered_on_its_field(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['signing' => null]));

        $this->assertBackWithRefusal($this->put(self::page().'/signing', ['holdsMemberships' => '1', 'signaturesExpire' => 'yes', 'signatureLifetimeDays' => '', 'etag' => self::TAG]),
            self::page().'/signing', 'Say how many days a signature counts, or choose that signatures do not expire.', 'documentSigning-signatureLifetimeDays');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/signing'));
    }

    public function test_a_document_that_cannot_be_signed_or_is_deleted_is_refused_in_the_modal_in_the_servers_words_with_the_choice_put_back(): void
    {
        foreach ([[409, 'documentNotSignable', 'Only a document for everyone with no file can be signed. Remove its files and let everyone read it, then require signing.'],
            [409, 'documentRetired', 'This document is deleted. You can\'t require signing on it.']] as [$status, $code, $words]) {
            $this->api->forgetAnswers();
            $this->signInHolding(self::MANAGER);
            $this->api->answer('PUT', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/signing', $status, A::refusal($code, $words));
            $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['signing' => null]));

            $this->call('PUT', self::page().'/signing', ['holdsMemberships' => '1', 'signaturesExpire' => 'no', 'etag' => self::TAG], [], [], InPlace::fromModal(url(self::page())))
                ->assertRedirect(self::page().'/signing');
            $form = $this->get(self::page().'/signing', [AnswerModal::HEADER => '1']);

            $form->assertSee(e($words), false)->assertSee('name="holdsMemberships" value="1" checked', false);
        }
    }

    public function test_stop_requiring_signing_sends_the_clear_and_redraws_every_card_and_a_document_signed_is_refused_in_the_card(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url(self::page());
        $words = 'Someone has signed this agreement, so it must stay one. Delete it to stop asking for it.';
        $this->api->answer('DELETE', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/signing', 200, self::document(['signing' => null, 'etag' => self::NEWER]));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['signing' => null, 'etag' => self::NEWER]));
        $this->api->answer('DELETE', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/signing', 409, A::refusal('documentHasSignatures', $words));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());

        $this->call('DELETE', self::page().'/signing', ['etag' => self::TAG], [], [], InPlace::pressed(ShowDocument::SIGNING, $shown))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $shown);
        $cleared = (string) $this->get($shown, InPlace::read(ShowDocument::SIGNING))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#name="etag" value="([^"]*)"#', InPlace::part($cleared, 'documentHead'), $redrawn), 'The redrawn head carries a tag.');
        $this->call('DELETE', self::page().'/signing', ['etag' => html_entity_decode($redrawn[1] ?? '', ENT_QUOTES)], [], [], InPlace::pressed(ShowDocument::SIGNING, $shown))->assertRedirect($shown);
        $refused = (string) $this->get($shown, InPlace::read(ShowDocument::SIGNING))->assertOk()->getContent();

        $this->assertStringContainsString('Not signed.', InPlace::part($cleared, ShowDocument::SIGNING_CARD));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Sample liability waiver no longer needs to be signed.</div>', $cleared);
        $this->assertStringContainsString(e($words), InPlace::part($refused, ShowDocument::SIGNING_CARD));
        $this->assertSame([self::TAG, self::NEWER], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('DELETE', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/signing')));
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::NEWER).'">', InPlace::part($refused, ShowDocument::SIGNING_CARD), 'The box Stop requiring signing carries the tag it was refused with, so a press again over a change made meanwhile is refused.');
    }

    public function test_an_agreements_publish_form_asks_whether_everyone_signs_again_unticked_with_a_day_from_tomorrow_in_the_organizations_time(): void
    {
        $this->travelTo(new \DateTimeImmutable('2030-01-15T03:00:00Z'));
        $this->signInHolding(self::MANAGER, 'America/New_York');
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());

        $form = $this->get(self::page().'/edit');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Publish a new version of Sample liability waiver', 'It takes effect immediately, and people sign it from then on.', 'Title', 'Text', 'Preview',
            'Who can read it', 'Everyone', ShowDocument::READ_BY_EVERYONE, 'Where it is shown', 'Show it in the menu', 'Require everyone to sign again', 'Leave it unticked for a correction that only matters from now on.', 'By', 'From this day a signature of an earlier version no longer counts.', 'Publish version 4']);
        $form->assertDontSee('Do signatures expire?');
        $form->assertSee(DocumentForm::OLDER_FORMAT);
        $html = (string) $form->getContent();
        $this->assertMatchesRegularExpression('/name="signAgain" value="yes"(?![^>]*checked)[^>]*aria-describedby/', $html, 'The tick starts unticked.');
        $this->assertMatchesRegularExpression('/<fieldset class="[^"]*mh-choices[^"]*" data-testid="audienceGroup" disabled>/', $html, 'An agreement is read by everyone, so who can read it is drawn disabled.');
        $this->assertSame([], [...$this->api->callsTo('GET', '/api/v1/plans'), ...$this->api->callsTo('GET', '/api/v1/roles'), ...$this->api->callsTo('GET', '/api/v1/certifications')], 'Nothing is read to choose from.');
        $form->assertSee('data-mh-shown-when="signAgain:yes"', false)->assertSee('name="signAgainBy" value="" min="2030-01-15"', false);
    }

    public function test_the_publish_form_of_an_agreement_written_in_markdown_says_nothing_of_an_older_format(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('release'), 200, self::document(['bodyFormat' => 'markdown']));

        $this->get(self::page().'/edit')->assertOk()->assertSee('Publish version 4')->assertDontSee(DocumentForm::OLDER_FORMAT);
    }

    public function test_publishing_unticked_sends_no_day_and_says_everyone_stays_current(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());
        $this->api->answer('POST', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions', 201, self::document(['version' => 4]));

        $this->patch(self::page(), ['title' => 'Sample liability waiver', 'body' => 'New words.', 'signAgainBy' => '2030-02-01', 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)])
            ->assertRedirect(self::page());

        $call = $this->api->callsTo('POST', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions')[0];
        $this->assertSame(['title' => 'Sample liability waiver', 'body' => 'New words.'], $call['body']);
        $this->assertSame(str_repeat('k', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->assertSame('Version 4 of Sample liability waiver is published. Everyone who signed an earlier version stays current.', session('admin.done'));
    }

    public function test_publishing_ticked_with_a_day_sends_it_and_says_by_when_everyone_must_sign(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());
        $this->api->answer('POST', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions', 201, self::document(['version' => 4]));

        $this->patch(self::page(), ['title' => 'Sample liability waiver', 'body' => 'New words.', 'signAgain' => 'yes', 'signAgainBy' => '2030-02-01', 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)])
            ->assertRedirect(self::page());

        $this->assertSame(['title' => 'Sample liability waiver', 'body' => 'New words.', 'signAgainBy' => '2030-02-01'], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions')[0]['body']);
        $this->assertSame('Version 4 of Sample liability waiver is published. Everyone who signed an earlier version must sign it by 1 Feb 2030.', session('admin.done'));
    }

    public function test_publishing_ticked_with_no_day_sends_nothing_and_asks_for_the_day_and_a_refused_day_is_drawn_at_its_field_with_the_tick_put_back(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());

        $this->assertBackWithRefusal($this->patch(self::page(), ['title' => 'Sample liability waiver', 'body' => 'New words.', 'signAgain' => 'yes', 'signAgainBy' => '', 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)]),
            self::page().'/edit', 'Choose the day by which everyone must sign again.', 'document-signAgainBy');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions'));

        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());
        $this->api->answer('POST', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions', 400, A::refusal('malformed', 'Check the day to sign again by.', ['signAgainBy' => 'Choose a day after today, so that people have time to sign.']));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());
        $this->patch(self::page(), ['title' => 'Sample liability waiver', 'body' => 'New words.', 'signAgain' => 'yes', 'signAgainBy' => '2030-01-15', 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)])
            ->assertRedirect(self::page().'/edit');
        $form = $this->get(self::page().'/edit');

        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="document-signAgainBy"/', (string) $form->getContent());
        $form->assertSee('Check the day to sign again by.')->assertSee('name="signAgain" value="yes" checked', false)
            ->assertSee('name="signAgainBy" value="2030-01-15"', false)->assertSee('Choose a day after today, so that people have time to sign.');
    }

    public function test_the_versions_of_an_agreement_add_the_day_to_sign_again_by(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions', 200, A::list([self::version(1), self::version(2, ['signAgainBy' => '2030-02-01'])]));

        $page = $this->get(self::page());

        $page->assertSeeInOrder(['id="documentVersions"', 'Version', 'Title', 'Files', 'Made by', 'Saved', 'Sign again by'], false);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('data-testid="versionSignAgainBy" data-label="Sign again by"></td>', $html);
        $this->assertStringContainsString('data-testid="versionSignAgainBy" data-label="Sign again by">1 Feb 2030</td>', $html);
    }

    public function test_a_version_says_by_when_everyone_signs_again_above_its_text_drawn_as_it_was_drawn(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions/2', 200, self::version(2, ['signAgainBy' => '2030-02-01', 'body' => "First line.\n# not a heading\n*not emphasis*\n"]));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions/3', 200, self::version(3, ['bodyFormat' => 'marks', 'body' => "# A heading\n*emphasis*\n"]));

        $plain = $this->get(self::page().'/versions/2');
        $marks = $this->get(self::page().'/versions/3');

        $plain->assertOk()->assertSeeInOrder(['Everyone who signed an earlier version must sign this one by 1 Feb 2030.', 'First line.']);
        $plain->assertSee('<p class="">First line.</p>', false)->assertSee('<p class=""># not a heading</p>', false)->assertSee('<p class="mb-0">*not emphasis*</p>', false);
        $plain->assertDontSee('<em>', false)->assertDontSee('not a heading</h3>', false);
        $marks->assertOk()->assertDontSee('must sign this one by');
        $marks->assertSee('A heading</h3>', false)->assertSee('<em>emphasis</em>', false);
    }
}
