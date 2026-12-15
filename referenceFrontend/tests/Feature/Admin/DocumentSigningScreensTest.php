<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Documents\DocumentForm;
use App\Http\Controllers\Admin\Documents\ListDocuments;
use App\Http\Controllers\Admin\Documents\ShowDocument;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Kit\NoPermission;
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
        // A document's page reads the three lists Who can read it is chosen from, where it is drawn to choose from: empty here unless a test says.
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([]));
        // A document's page lists its versions under its overview, read with it: none here unless a test says.
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('release').'/versions', 200, A::list([]));
    }

    /** The permissions of a person who looks after documents and agreements. */
    private const array MANAGER = ['messages.document.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create', 'messages.documentSigning.delete', 'messages.documentSigning.edit'];

    /** The version tag of the agreement as the API answers it. */
    private const string TAG = '"r0816ef06efab0c34788a2cb5c38ef3b8"';

    /**
     * A document as the API gives it, the agreement by default: for everyone, with no file, signed.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function document(array $fields = []): array
    {
        return ['id' => A::id('releasexxxxxxxxxxxxxxx'), 'etag' => '"r0816ef06efab0c34788a2cb5c38ef3b8"', 'title' => 'Sample liability waiver', 'description' => '', 'body' => "You take part at your own risk.\n- not a list\n", 'bodyFormat' => 'plain', 'pdf' => null,
            'audience' => null, 'inMenu' => false, 'signing' => ['requiredFor' => ['membership'], 'holdsMembershipsFrom' => '2030-02-01', 'signatureLifetimeDays' => 365, 'holding' => true], 'version' => 3, 'changedAt' => A::MOMENT,
            'retiredAt' => null, 'linkUrl' => null, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => true, 'inAudience' => true], 'audienceInUse' => true, 'files' => [], ...$fields];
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
        return ['id' => A::id($word), 'etag' => '"rdf045e42079d4d5d7987a94c99e66107"', 'title' => $title, 'description' => '', 'audience' => null, 'audienceInUse' => true, 'inMenu' => false, 'signing' => $signing, 'version' => 1, 'bodyFormat' => 'markdown', 'changedAt' => A::MOMENT, 'retiredAt' => null,
            'linkUrl' => null, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => true, 'inAudience' => true]];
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
        return ['etag' => '"r21f852fcdfd6f22a3696313ea7de909f"', 'documentId' => A::id('releasexxxxxxxxxxxxxxx'), 'number' => $number, 'title' => 'Sample liability waiver', 'body' => "You take part at your own risk.\n", 'bodyFormat' => 'plain', 'linkUrl' => null, 'pdf' => null,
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
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([self::heading('releasexxxxxxxxxxxxxxx', 'Sample liability waiver', ['requiredFor' => [], 'holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null, 'holding' => false])]));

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
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([
            self::heading('rulesxxxxxxxxxxxxxxxxx', 'Sample shop rules', null),
            self::heading('releasexxxxxxxxxxxxxxx', 'Sample liability waiver', ['requiredFor' => [], 'holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null, 'holding' => false]),
        ]));
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([self::heading('releasexxxxxxxxxxxxxxx', 'Sample liability waiver', ['requiredFor' => [], 'holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null, 'holding' => false])]));
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([self::heading('rulesxxxxxxxxxxxxxxxxx', 'Sample shop rules', null)]));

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

    public function test_a_document_that_need_not_be_signed_draws_its_signing_tick_off_and_open_and_its_text_in_the_editor(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['signing' => null, 'bodyFormat' => 'marks', 'body' => "# Rules\n- one\n"]));

        $html = (string) $this->get(self::page())->assertOk()->getContent();

        $form = InPlace::part($html, ShowDocument::FORM_PART);
        $this->assertMatchesRegularExpression('#<input[^>]*id="documentSigned"[^>]*>#', $form);
        $this->assertDoesNotMatchRegularExpression('#<input[^>]*id="documentSigned"[^>]*checked#', $form, 'It must be signed starts off.');
        $this->assertStringContainsString('<fieldset class="mb-0" data-testid="signingGroup">', $form, 'The group is open to a person who manages agreements.');
        $this->assertStringContainsString("# Rules\n- one\n</textarea>", $form, 'The text stands in the editor as it was written.');
        $this->assertStringContainsString('People who can read it will be asked to sign it.', $form);
    }

    public function test_an_agreement_draws_its_terms_as_fields_its_text_as_typed_with_publish_version_and_who_can_read_it_and_add_file_open(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());

        $html = (string) $this->get(self::page())->assertOk()->getContent();

        $form = InPlace::part($html, ShowDocument::FORM_PART);
        $this->assertMatchesRegularExpression('#<input[^>]*id="documentSigned"[^>]*checked#', $form, 'It must be signed is on.');
        $this->assertMatchesRegularExpression('#<input[^>]*id="documentSigning-requiredForMembership"[^>]*checked#', $form, 'It holds a membership.');
        $this->assertStringContainsString('Holds a membership until it is signed, from 1 Feb 2030.', $form, 'And from which day, under its tick.');
        $this->assertMatchesRegularExpression('#name="signatureLifetimeDays"[^>]*value="365"#', $form, 'A signature counts for its days.');
        $this->assertStringContainsString('data-testid="publishVersion">Publish version 4</a>', $form);
        $this->assertStringContainsString('<p class="mb-0">- not a list</p>', $form, 'A version kept as typed reads no mark.');
        $this->assertStringNotContainsString('<li>', $form);
        $this->assertStringContainsString('<fieldset class="mb-0" data-testid="audienceGroup">', $form, 'Who can read an agreement is chosen as on any document.');
        $this->assertMatchesRegularExpression('#<a [^>]*data-testid="addFile"#', InPlace::part($html, 'documentFiles'), 'Add file is open on an agreement.');
    }

    public function test_the_group_required_for_draws_its_three_ticks_in_order_with_their_words_and_a_save_sends_it_whole_where_a_tick_changed(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['signing' => ['requiredFor' => ['membership', 'access'], 'holdsMembershipsFrom' => '2030-02-01', 'signatureLifetimeDays' => 365, 'holding' => true]]));
        $this->api->respond('PUT', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/signing', 200, self::document());

        $form = InPlace::part((string) $this->get(self::page())->assertOk()->getContent(), ShowDocument::FORM_PART);
        $group = substr($form, (int) strpos($form, 'data-testid="requiredFor"'));
        $group = substr($group, 0, (int) strpos($group, '</fieldset>'));

        $this->assertStringContainsString('<legend class="form-label">Required for</legend>', $group);
        $words = ['What asks everyone to sign it. A document for a set is asked only of the people in the set.',
            'Membership', 'Joining asks it before paying. A membership that begins tomorrow or later stays pending until it is signed.', 'Holds a membership until it is signed, from 1 Feb 2030.',
            'Classes and events', 'Every class and event in the building asks it at registration and check-in. An online session asks none.',
            'Entering the building and using tools', 'Every door and tool asks it. A shop that needs more lists its own on its area.'];
        $at = 0;
        foreach ($words as $line) {
            $found = strpos($group, $line, $at);
            $this->assertIsInt($found, $line);
            $at = $found;
        }
        $this->assertMatchesRegularExpression('#<input[^>]*id="documentSigning-requiredForMembership"[^>]*checked#', $group);
        $this->assertDoesNotMatchRegularExpression('#<input[^>]*id="documentSigning-requiredForEvents"[^>]*checked#', $group);
        $this->assertMatchesRegularExpression('#<input[^>]*id="documentSigning-requiredForAccess"[^>]*checked#', $group);

        $sent = ['inMenu' => '0', 'signing' => '1', 'requiredForMembership' => '1', 'requiredForEvents' => '0', 'requiredForAccess' => '1', 'signaturesExpire' => 'yes', 'signatureLifetimeDays' => '365', 'etag' => self::TAG];
        $this->patch(self::page(), $sent)->assertRedirect(self::page());
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/signing'), 'Nothing changed, nothing sent.');
        $this->patch(self::page(), [...$sent, 'requiredForEvents' => '1'])->assertRedirect(self::page());
        $this->assertSame([['requiredFor' => ['membership', 'events', 'access'], 'signatureLifetimeDays' => 365]], array_column($this->api->callsTo('PUT', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/signing'), 'body'), 'Sent whole.');
    }

    public function test_one_holding_no_membership_whose_signatures_never_run_out_draws_both_so(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['signing' => ['requiredFor' => [], 'holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null, 'holding' => false]]));

        $form = InPlace::part((string) $this->get(self::page())->getContent(), ShowDocument::FORM_PART);

        $this->assertDoesNotMatchRegularExpression('#<input[^>]*id="documentSigning-requiredForMembership"[^>]*checked#', $form);
        $this->assertStringNotContainsString('data-testid="signingHolds"', $form);
        $this->assertMatchesRegularExpression('#name="signaturesExpire"[^>]*value="no"[^>]*checked#', $form, 'Signatures never expire.');
    }

    public function test_one_that_holds_memberships_and_is_for_a_set_says_it_holds_nobody_while_it_is(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['audience' => ['set' => 'goodStanding', 'record' => null], 'signing' => ['requiredFor' => ['membership'], 'holdsMembershipsFrom' => '2030-02-01', 'signatureLifetimeDays' => 365, 'holding' => false]]));

        $form = InPlace::part((string) $this->get(self::page())->assertOk()->getContent(), ShowDocument::FORM_PART);

        $this->assertMatchesRegularExpression('#<input[^>]*id="documentSigning-requiredForMembership"[^>]*checked#', $form, 'The tick stays as it is.');
        $this->assertStringContainsString('Not holding anyone while the document is for members in good standing.', $form);
        $this->assertStringNotContainsString('data-testid="signingHolds"', $form);
    }

    public function test_a_deleted_agreement_draws_its_signing_terms_disabled(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['retiredAt' => A::MOMENT]));

        $form = InPlace::part((string) $this->get(self::page())->getContent(), ShowDocument::FORM_PART);

        $this->assertStringContainsString('<fieldset class="mb-0" disabled="" data-testid="signingGroup">', $form);
        $this->assertMatchesRegularExpression('#<input[^>]*id="documentSigned"[^>]*checked#', $form);
        $this->assertStringNotContainsString('data-testid="signingNoPermission"', $form, 'A deleted document says why at its Save, not as a permission.');
    }

    public function test_a_person_who_may_not_manage_agreements_is_shown_the_signing_group_disabled_and_publish_version_disabled(): void
    {
        $this->signInHolding(['messages.document.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create']);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]]));

        $html = (string) $this->get(self::page())->assertOk()->getContent();

        $form = InPlace::part($html, ShowDocument::FORM_PART);
        $this->assertStringContainsString('<fieldset class="mb-0" disabled="" data-testid="signingGroup">', $form);
        $this->assertStringContainsString('data-testid="signingNoPermission">'.NoPermission::WORDS.'</div>', $form);
        InPlace::assertDisabledIn($form, 'publishVersion');
        $this->assertControlsDisabledNotLeftOut(self::page(), [PermissionKey::MessagesDocumentView], function (): void {
            $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());
        }, ['discard', 'discardItem']);
        $this->assertControlsDisabledNotLeftOut(self::page(), [PermissionKey::MessagesDocumentView], function (): void {
            $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document(['signing' => null]));
        }, ['discard', 'discardItem']);
    }

    public function test_an_admin_who_manages_agreements_and_not_documents_is_shown_create_document_disabled_and_why(): void
    {
        $this->signInHolding(['messages.documentSigning.delete', 'messages.documentSigning.edit']);
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([]));

        $page = $this->get('/admin/documents');

        InPlace::assertDisabledIn((string) $page->getContent(), 'createPage', ListDocuments::AGREEMENTS_ONLY);
    }

    public function test_a_yes_with_no_number_of_days_sends_nothing_and_is_answered_on_its_field(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());

        $this->patch(self::page(), ['inMenu' => '0', 'signing' => '1', 'requiredForMembership' => '1', 'requiredForEvents' => '0', 'requiredForAccess' => '0', 'signaturesExpire' => 'yes', 'signatureLifetimeDays' => '', 'etag' => self::TAG])->assertRedirect(self::page());
        $html = (string) $this->get(self::page())->getContent();

        $this->assertStringContainsString('Say how many days a signature counts, or choose that signatures do not expire.', $html);
        $this->assertMatchesRegularExpression('#name="signatureLifetimeDays"[^>]*aria-invalid="true"#', $html, 'It is answered at Days.');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/signing'));
    }

    public function test_an_agreements_publish_form_asks_whether_everyone_signs_again_unticked_with_a_day_from_tomorrow_in_the_organizations_time(): void
    {
        $this->travelTo(new \DateTimeImmutable('2030-01-15T03:00:00Z'));
        $this->signInHolding(self::MANAGER, 'America/New_York');
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());

        $form = $this->get(self::page().'/versions/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Back to Sample liability waiver', 'Publish version 4 of Sample liability waiver', 'Publish version 4', 'It takes effect immediately, and people sign it from then on.', 'Type', 'Title', 'Text', 'Preview',
            'Signing again', 'Require everyone to sign again', 'Leave it unticked for a correction that only matters from now on.', 'By', 'From this day a signature of an earlier version no longer counts.']);
        $form->assertDontSee('Show it in the menu');
        $form->assertDontSee('Who can read it')->assertSee('data-mh-page data-testid="publishForm"', false);
        $form->assertDontSee('Do signatures expire?');
        $form->assertSee(DocumentForm::OLDER_FORMAT);
        $html = (string) $form->getContent();
        $this->assertMatchesRegularExpression('/name="signAgain" value="yes"(?![^>]*checked)[^>]*aria-describedby/', $html, 'The tick starts unticked.');
        $this->assertSame([], [...$this->api->callsTo('GET', '/api/v1/plans'), ...$this->api->callsTo('GET', '/api/v1/roles'), ...$this->api->callsTo('GET', '/api/v1/certifications')], 'Nothing is read to choose from.');
        $form->assertSee('data-mh-shown-when="signAgain:yes"', false)->assertSee('name="signAgainBy" value="" min="2030-01-15"', false);
    }

    public function test_the_publish_form_of_an_agreement_written_in_markdown_says_nothing_of_an_older_format(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('release'), 200, self::document(['bodyFormat' => 'markdown']));

        $this->get(self::page().'/versions/new')->assertOk()->assertSee('Publish version 4')->assertDontSee(DocumentForm::OLDER_FORMAT);
    }

    public function test_publishing_unticked_sends_no_day_and_says_everyone_stays_current(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());
        $this->api->respond('POST', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions', 201, self::document(['version' => 4]));

        $this->post(self::page().'/versions', ['title' => 'Sample liability waiver', 'body' => 'New words.', 'signAgainBy' => '2030-02-01', 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)])
            ->assertRedirect(self::page());

        $call = $this->api->callsTo('POST', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions')[0];
        $this->assertSame(['title' => 'Sample liability waiver', 'body' => 'New words.'], $call['body']);
        $this->assertSame(str_repeat('k', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->assertSame('Version published', session('admin.done'));
    }

    public function test_publishing_ticked_with_a_day_sends_it_and_says_by_when_everyone_must_sign(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());
        $this->api->respond('POST', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions', 201, self::document(['version' => 4]));

        $this->post(self::page().'/versions', ['title' => 'Sample liability waiver', 'body' => 'New words.', 'signAgain' => 'yes', 'signAgainBy' => '2030-02-01', 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)])
            ->assertRedirect(self::page());

        $this->assertSame(['title' => 'Sample liability waiver', 'body' => 'New words.', 'signAgainBy' => '2030-02-01'], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions')[0]['body']);
        $this->assertSame('Version published', session('admin.done'));
    }

    public function test_publishing_ticked_with_no_day_sends_nothing_and_asks_for_the_day_and_a_refused_day_is_drawn_at_its_field_with_the_tick_put_back(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());

        $this->assertBackWithRefusal($this->post(self::page().'/versions', ['title' => 'Sample liability waiver', 'body' => 'New words.', 'signAgain' => 'yes', 'signAgainBy' => '', 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)]),
            self::page().'/versions/new', 'Choose the day by which everyone must sign again.', 'document-signAgainBy');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions'));

        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());
        $this->api->respond('POST', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions', 400, A::refusal('invalidArgument', 'Check the day to sign again by.', ['signAgainBy' => 'Choose a day after today, so that people have time to sign.']));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());
        $this->post(self::page().'/versions', ['title' => 'Sample liability waiver', 'body' => 'New words.', 'signAgain' => 'yes', 'signAgainBy' => '2030-01-15', 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)])
            ->assertRedirect(self::page().'/versions/new');
        $form = $this->get(self::page().'/versions/new');

        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="document-signAgainBy"/', (string) $form->getContent());
        $form->assertSee('Check the day to sign again by.')->assertSee('name="signAgain" value="yes" checked', false)
            ->assertSee('name="signAgainBy" value="2030-01-15"', false)->assertSee('Choose a day after today, so that people have time to sign.');
    }

    public function test_the_versions_of_an_agreement_add_the_day_to_sign_again_by(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions', 200, A::list([self::version(1), self::version(2, ['signAgainBy' => '2030-02-01'])]));

        $page = $this->get(self::page());

        $page->assertSeeInOrder(['id="documentVersions"', 'Version', 'Title', 'Files', 'Made by', 'Saved', 'Sign again by'], false);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('data-testid="versionSignAgainBy" data-label="Sign again by"></td>', $html);
        $this->assertStringContainsString('data-testid="versionSignAgainBy" data-label="Sign again by">1 Feb 2030</td>', $html);
    }

    public function test_a_version_says_by_when_everyone_signs_again_above_its_text_drawn_as_it_was_drawn(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions/2', 200, self::version(2, ['signAgainBy' => '2030-02-01', 'body' => "First line.\n# not a heading\n*not emphasis*\n"]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx').'/versions/3', 200, self::version(3, ['bodyFormat' => 'marks', 'body' => "# A heading\n*emphasis*\n"]));
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('releasexxxxxxxxxxxxxxx'), 200, self::document());

        $plain = $this->get(self::page().'/versions/2');
        $marks = $this->get(self::page().'/versions/3');

        $plain->assertOk()->assertSeeInOrder(['Everyone who signed an earlier version must sign this one by 1 Feb 2030.', 'First line.']);
        $plain->assertSee('<p class="">First line.</p>', false)->assertSee('<p class=""># not a heading</p>', false)->assertSee('<p class="mb-0">*not emphasis*</p>', false);
        $plain->assertDontSee('<em>', false)->assertDontSee('not a heading</h3>', false);
        $marks->assertOk()->assertDontSee('must sign this one by');
        $marks->assertSee('A heading</h3>', false)->assertSee('<em>emphasis</em>', false);
    }
}
