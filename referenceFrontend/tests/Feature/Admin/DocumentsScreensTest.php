<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Documents\ShowDocument;
use App\Http\Middleware\RespondToModal;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Admin\AdminMenuGroup;
use App\Support\SignIn\TokenGrant;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;

/**
 * The admin's screens for documents (docs/design.md CNT-1 to CNT-4, CNT-7, SEC-19), with the client faked:
 * the Documents screen with each document's audience, whether it is in the menu, its version and status,
 * and the menu entry; the old addresses under /admin/pages, each a permanent redirect; the page that
 * creates a document, with its idempotency key, its audience, its tick for the menu and Preview; a
 * document's page, its four cards for a document in the menu, one not, and a deleted one, who can read it
 * and the menu with no press of their own; Edit, a page at the full width, which publishes the text as a
 * version, sending the version tag it was drawn with, a save over a change made since drawn on the page
 * with what was typed put back, and a form without its tag sending nothing; Delete; a file added, saved
 * and removed; and its versions, each read only. Who can read it and the menu saved with the text are
 * DocumentEditPageTest's.
 */
final class DocumentsScreensTest extends AdminScreenTestCase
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
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page').'/versions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('lathe').'/versions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('goneRole').'/versions', 200, A::list([]));
    }

    /** The permissions of a person who looks after documents. */
    private const array MANAGER = ['messages.document.view', 'messages.document.create', 'messages.document.delete', 'messages.document.edit', 'messages.documentVersion.create'];

    /** The version tag of the document as the API answers it. */
    private const string TAG = '"rfc7b2ede966456b3d0dbb0385a735411"';

    /** The version tag of the document after someone else changed it. */
    private const string NEWER = '"r0000000000000000000000000000beef"';

    /** The words of the server's refusal of a save over a change made since. */
    private const string CHANGED = 'Someone changed this since you opened it. Open it again and make your change there.';

    /**
     * A document as the API gives it.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function document(array $fields = []): array
    {
        return ['id' => A::id('page'), 'etag' => '"rfc7b2ede966456b3d0dbb0385a735411"', 'title' => 'Sample shop rules', 'description' => '', 'body' => "# Before you start\nRead *all* of it.\n",
            'audience' => ['set' => 'goodStanding', 'record' => null], 'inMenu' => true, 'signing' => null, 'version' => 3, 'bodyFormat' => 'markdown', 'changedAt' => A::MOMENT, 'retiredAt' => null,
            'linkUrl' => null, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => true, 'inAudience' => true], 'audienceInUse' => true,
            'files' => [self::file('rulesFile', 'rules.pdf', 'pdf'), self::file('mapFile', 'map.png', 'png')], ...$fields];
    }

    /**
     * A file of a document as the API gives it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  string  $type  Its type.
     * @return array<string, mixed>
     */
    private static function file(string $word, string $name, string $type): array
    {
        return ['id' => A::id($word), 'name' => $name, 'type' => $type, 'sizeBytes' => 1500, 'putAt' => A::MOMENT];
    }

    /**
     * A row of the list of every document.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  ?array<string, mixed>  $audience  Its audience; null for everyone.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function heading(string $word, string $title, ?array $audience, array $fields = []): array
    {
        return ['id' => A::id($word), 'etag' => '"r1d190318e149f56aeb7c0ee36f745618"', 'title' => $title, 'description' => '', 'audience' => $audience, 'audienceInUse' => true, 'inMenu' => true, 'signing' => null, 'version' => 1, 'bodyFormat' => 'markdown', 'changedAt' => A::MOMENT, 'retiredAt' => null,
            'linkUrl' => null, 'yours' => ['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => true, 'inAudience' => true], ...$fields];
    }

    /**
     * A plan as listPlans gives it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function plan(string $word, string $name): array
    {
        return ['id' => A::id($word), 'etag' => '"r1d190318e149f56aeb7c0ee36f745618"', 'name' => $name, 'price' => ['amount' => 2500, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 1,
            'gracePeriodSeconds' => 1209600, 'firstTermStartsAfterProgram' => null, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'areas' => [], 'hours' => []];
    }

    /**
     * A certification as listCertifications gives it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  ?string  $retiredAt  When it was deleted; null while it is in use.
     * @return array<string, mixed>
     */
    private static function certification(string $word, string $name, ?string $retiredAt = null): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r1d190318e149f56aeb7c0ee36f745618"', 'name' => $name, 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'program' => null, 'refresherProgram' => null,
            'removesFromProgramChannel' => false, 'permissions' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => $retiredAt, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }

    /**
     * A version of the document as the API gives it.
     *
     * @param  int  $number  Its number.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function version(int $number, array $fields = []): array
    {
        return ['etag' => '"r9572fed0021ead92f75d748c8cbc6d01"', 'documentId' => A::id('page'), 'number' => $number, 'title' => 'Sample shop rules', 'body' => "Read it.\n", 'bodyFormat' => 'marks', 'linkUrl' => null, 'pdf' => null,
            'files' => [], 'madeByPersonId' => A::id('writer'), 'signAgainBy' => null, 'createdAt' => A::MOMENT, ...$fields];
    }

    /** Answer the three lists the audience choice is made from. */
    private function answerChoices(): void
    {
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([self::plan('basicPlan', 'Sample basic')]));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('steward', 'Sample steward')]));
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([self::certification('lathe', 'Sample lathe'), self::certification('oldSaw', 'Sample old saw', A::MOMENT)]));
    }

    public function test_each_old_address_answers_a_permanent_redirect_to_its_new_one_with_its_parameters_and_its_query(): void
    {
        $moved = [
            '/admin/pages' => '/admin/documents',
            '/admin/pages?cursor=nextPages' => '/admin/documents?cursor=nextPages',
            '/admin/pages/new' => '/admin/documents/new',
            '/admin/pages/'.A::id('page') => '/admin/documents/'.A::id('page'),
            '/admin/pages/'.A::id('page').'/versions/2' => '/admin/documents/'.A::id('page').'/versions/2',
            '/admin/pages/'.A::id('page').'/files/'.A::id('rulesFile') => '/admin/documents/'.A::id('page').'/files/'.A::id('rulesFile'),
            '/admin/search/pages?search=rules' => '/admin/search/documents?search=rules',
            '/portal/pages' => '/portal/documents',
            '/portal/pages/'.A::id('page') => '/portal/documents/'.A::id('page'),
            '/portal/pages/'.A::id('page').'/files/'.A::id('rulesFile') => '/portal/documents/'.A::id('page').'/files/'.A::id('rulesFile'),
            '/portal/search/pages?search=rules&cursor=two' => '/portal/search/documents?cursor=two&search=rules',
        ];

        foreach ($moved as $old => $new) {
            $this->get($old)->assertStatus(301)->assertRedirect(url($new));
        }
        $this->assertSame([], $this->api->callsBesideTheOrganization(), 'A redirect calls nothing.');
    }

    public function test_the_menu_draws_documents_disabled_for_a_person_the_page_would_refuse_and_enabled_for_one_who_sets_signing(): void
    {
        $this->signInHolding(['messages.mailingList.view']);
        $this->api->respond('GET', '/api/v1/mailingLists', 200, A::list([]));

        self::assertMenuDisables($this->get('/admin/mailing-lists')->assertOk(), 'Documents');

        $this->signInHolding(['messages.documentSigning.edit', 'messages.mailingList.view']);
        $this->api->respond('GET', '/api/v1/mailingLists', 200, A::list([]));

        self::assertMenuOffers($this->get('/admin/mailing-lists')->assertOk(), 'Documents');
    }

    public function test_the_list_names_each_documents_audience_whether_it_is_in_the_menu_its_version_and_status(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([
            self::heading('rules', 'Sample shop rules', ['set' => 'onPlan', 'record' => ['id' => A::id('basicPlan'), 'etag' => '"rec72186e4c80fec5619d1ff6f24f4fb6"', 'name' => 'Sample basic']]),
            self::heading('lathe', 'Sample lathe notes', ['set' => 'certificationHolders', 'record' => ['id' => A::id('lathe'), 'etag' => '"r3cc5f50ff39a829d2611cf64237eec05"', 'name' => 'Sample lathe']], ['inMenu' => false]),
            self::heading('stewards', 'Sample steward notes', ['set' => 'roleHolders', 'record' => null], ['audienceInUse' => false]),
            self::heading('old', 'Sample old page', null, ['retiredAt' => A::MOMENT]),
        ], 'nextPages'));

        $page = $this->get('/admin/documents');

        self::assertAdminPage($page);
        self::assertMenuEntryIn($page, 'Documents', AdminMenuGroup::SetUp->label());
        $page->assertSeeInOrder(['Documents', 'Text and files for members or for everyone. Every change is kept as a version.', 'New document', 'Every document']);
        $page->assertSeeInOrder(['Title', 'Who can read it', 'In the menu', 'Version', 'Last updated', 'Status']);
        $page->assertSeeInOrder(['Sample shop rules', 'Members on the plan Sample basic', 'Yes', 'Version 1', 'Shown']);
        $page->assertSeeInOrder(['Sample lathe notes', 'Holders of the certification Sample lathe', 'No', 'Version 1', 'Shown']);
        $page->assertSeeInOrder(['Sample steward notes', 'People who hold a role', 'Yes', 'Shown to nobody', 'The plan, role or certification it is for is gone. Change who can read it.']);
        $page->assertSeeInOrder(['Sample old page', 'Everyone', 'Deleted']);
        $page->assertSee('href="'.url('/admin/documents/'.A::id('rules')).'?from='.urlencode('/admin/documents').'"', false);
        $page->assertSee('href="'.url('/admin/documents/new').'" data-mh-page data-testid="createPage"', false);
        $page->assertSee('href="'.url('/admin/documents?cursor=nextPages').'"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/documents'));
    }

    public function test_the_list_asks_no_plan_role_or_certification_where_no_document_names_one(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([self::heading('rules', 'Sample shop rules', ['set' => 'goodStanding', 'record' => null])]));

        $this->get('/admin/documents')->assertOk()->assertSee('Members in good standing');

        $this->assertSame([], [...$this->api->callsTo('GET', '/api/v1/plans'), ...$this->api->callsTo('GET', '/api/v1/roles'), ...$this->api->callsTo('GET', '/api/v1/certifications')]);
    }

    public function test_a_person_who_may_only_read_documents_is_shown_each_change_disabled(): void
    {
        $this->signInHolding(['messages.document.view']);
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]]));

        $list = $this->get('/admin/documents');
        $page = $this->get('/admin/documents/'.A::id('page'));

        self::assertMenuOffers($list, 'Documents');
        $list->assertSee('No document yet.');
        self::assertControlDisabled($list, 'createPage');
        self::assertControlDisabled($list, 'createFirstPage');
        foreach (['addFile', 'retirePage', 'removeFile', 'save'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<fieldset class="mb-0" disabled data-testid="textGroup">#', $html, 'The title and the text are drawn disabled.');
        InPlace::assertDisabledIn(InPlace::part($html, 'documentFiles'), 'addFile');
        InPlace::assertDisabledIn(InPlace::part($html, 'documentHead'), 'retirePage');
        $this->assertControlsDisabledNotLeftOut('/admin/documents', [PermissionKey::MessagesDocumentView], function (): void {
            $this->api->respond('GET', '/api/v1/documents', 200, A::list([]));
        });
        $this->assertControlsDisabledNotLeftOut('/admin/documents/'.A::id('page'), [PermissionKey::MessagesDocumentView], function (): void {
            $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        }, ['discard', 'discardItem']);
    }

    public function test_a_person_who_may_not_read_every_document_is_not_offered_them_and_is_refused_in_the_right_words(): void
    {
        $this->signInHolding(['members.person.identify', 'members.personList.view']);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([self::heading('rules', 'Sample shop rules', null)]));
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        foreach (['/admin/documents', '/admin/documents/'.A::id('page')] as $path) {
            $page = $this->get($path);

            self::assertAdminPage($page, 403);
            $page->assertSee('data-code="permissionMissing"', false)->assertSee('You do not have permission to do that.')->assertDontSee('Sample shop rules');
        }
        self::assertMenuDisables($page, 'Documents');
        $this->assertSame([], [...$this->api->callsTo('GET', '/api/v1/documents'), ...$this->api->callsTo('GET', '/api/v1/documents/'.A::id('page'))], 'No screen asks for what it would not draw.');
    }

    public function test_an_admin_whose_roles_powers_have_lapsed_is_led_to_the_second_factor_and_never_shown_a_members_list(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->fallback('GET', '/api/v1/tokens/current', 200, ['rolePowersLive' => false] + A::currentToken($this->personId, $this->signInSessionId, self::MANAGER));
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([self::heading('rules', 'Sample shop rules', null)]));
        // While the role's powers do not count, the server answers that the person may change nothing.
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]]));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());

        foreach (['/admin/documents', '/admin/documents/'.A::id('page')] as $path) {
            $refused = $this->get($path);

            self::assertAdminPage($refused, 403);
            $refused->assertSee('data-code="secondFactorNeeded"', false)->assertSee('data-testid="secondFactorAgain"', false)->assertSee('data-testid="confirmDialog"', false)->assertDontSee('Sample shop rules');
        }
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/documents'));
    }

    public function test_the_create_form_asks_the_title_the_body_who_can_read_it_and_the_menu_with_a_key(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();

        $form = $this->get('/admin/documents/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Back to Documents', 'New document', 'Create', 'It is kept as version 1.', 'Details', 'Text', 'Type', 'Title', 'Web address', 'Text', 'Written in Markdown. Preview shows the document as members will read it.', 'Preview', 'Who can read it',
            'Everyone', 'Members in good standing', 'Members on one plan', 'People who hold one role', 'Holders of one certification',
            'Plan', 'Sample basic', 'Role', 'Sample steward', 'Certification', 'Sample lathe', 'Where it is shown', 'Show it in the menu']);
        $form->assertSee('data-mh-page data-testid="documentForm"', false)->assertDontSee('data-testid="discard"', false)->assertDontSee('data-testid="pageFiles"', false);
        $form->assertDontSee('Sample old saw');
        $form->assertSee('name="audience" value="goodStanding" required checked', false);
        $form->assertSee('data-mh-shown-when="audience:certificationHolders"', false);
        $this->assertMatchesRegularExpression('/<input type="hidden" name="inMenu" value="0">\s*<div class="">\s*<label class="form-check" for="documentInMenu">\s*<input type="checkbox" class="form-check-input" id="documentInMenu" name="inMenu" value="1" checked/', (string) $form->getContent(), 'The tick starts ticked.');
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', (string) $form->getContent());
        $form->assertDontSee('name="etag"', false)->assertDontSee('data-testid="pagePreview"', false);
    }

    public function test_creating_a_document_sends_its_fields_in_the_menu_by_default_with_the_key_and_goes_to_its_page(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('POST', '/api/v1/documents', 201, self::document(['version' => 1, 'files' => []]));

        $sent = $this->post('/admin/documents', ['title' => 'Sample shop rules', 'body' => "# Before you start\r\nRead it.", 'audience' => 'onPlan',
            'planId' => A::id('basicPlan'), 'roleId' => A::id('steward'), 'inMenu' => '1', 'idempotencyKey' => str_repeat('k', 32)]);

        $sent->assertRedirect('/admin/documents/'.A::id('page'));
        $call = $this->api->callsTo('POST', '/api/v1/documents')[0];
        $this->assertSame(['title' => 'Sample shop rules', 'audience' => ['set' => 'onPlan', 'recordId' => A::id('basicPlan')], 'body' => "# Before you start\nRead it.", 'inMenu' => true], $call['body']);
        $this->assertSame(str_repeat('k', 32), $call['headers']['Idempotency-Key']);
        $this->assertNull(session('admin.done'));
    }

    public function test_a_new_document_asks_signing_and_create_sets_it_once_the_document_is_made(): void
    {
        $this->signInHolding([...self::MANAGER, 'messages.documentSigning.edit']);
        $this->answerChoices();

        $html = (string) $this->get('/admin/documents/new')->assertOk()->getContent();
        $card = substr($html, (int) strpos($html, 'data-testid="documentSigning"'));
        $this->assertStringContainsString('name="signing"', $card);
        $this->assertStringContainsString('name="requiredForMembership"', $card);
        $this->assertStringNotContainsString('data-testid="signingNoPermission"', $card, 'Signing is open to the person.');
        $this->assertStringContainsString('data-mh-shown-when="bodyType:text"', substr($html, (int) strpos($html, 'data-testid="documentSigningNew"') - 200, 400), 'Signing stands while the Type is Text.');

        $previewed = (string) $this->post('/admin/documents', ['title' => 'Rules', 'body' => 'Read it.', 'audience' => 'everyone', 'inMenu' => '1', 'idempotencyKey' => str_repeat('k', 32), 'preview' => '1',
            'bodyType' => 'text', 'signing' => '1', 'requiredForMembership' => '0', 'requiredForEvents' => '1', 'requiredForAccess' => '0', 'signaturesExpire' => 'no'])->getContent();
        $this->assertMatchesRegularExpression('#name="signing" value="1"[^>]*checked#', $previewed, 'Preview keeps the Signing ticks as it keeps the rest.');
        $this->assertMatchesRegularExpression('#name="requiredForEvents" value="1"[^>]*checked#', $previewed);
        $this->assertDoesNotMatchRegularExpression('#name="requiredForMembership" value="1"[^>]*checked#', $previewed);

        $this->api->respond('POST', '/api/v1/documents', 201, self::document(['version' => 1, 'files' => []]));
        $this->api->respond('PUT', '/api/v1/documents/'.A::id('page').'/signing', 200, self::document(['version' => 1, 'files' => [], 'signing' => ['requiredFor' => ['membership'], 'signatureLifetimeDays' => null, 'holdsMembershipsFrom' => null, 'holding' => true]]));
        $this->post('/admin/documents', ['title' => 'Sample shop rules', 'body' => 'Read it.', 'audience' => 'everyone', 'inMenu' => '1', 'idempotencyKey' => str_repeat('k', 32),
            'bodyType' => 'text', 'signing' => '1', 'requiredForMembership' => '1', 'requiredForEvents' => '0', 'requiredForAccess' => '0', 'signaturesExpire' => 'no'])
            ->assertRedirect('/admin/documents/'.A::id('page'));

        $set = $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('page').'/signing');
        $this->assertCount(1, $set, 'Signing is set once the document is made.');
        $this->assertSame(['membership'], $set[0]['body']['requiredFor'] ?? null);
        $this->assertSame('"rfc7b2ede966456b3d0dbb0385a735411"', $set[0]['headers']['If-Match'] ?? null, 'With the tag the creation answered.');
    }

    public function test_a_document_unticked_is_created_off_the_menu_and_one_for_everyone_with_no_audience(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('POST', '/api/v1/documents', 201, self::document(['audience' => null, 'inMenu' => false, 'files' => []]));

        $this->post('/admin/documents', ['title' => 'Open hours', 'body' => '', 'audience' => 'everyone', 'inMenu' => '0', 'idempotencyKey' => str_repeat('k', 32)]);

        $this->assertSame(['title' => 'Open hours', 'audience' => null, 'body' => '', 'inMenu' => false], $this->api->callsTo('POST', '/api/v1/documents')[0]['body']);
    }

    public function test_a_certification_chosen_with_none_named_is_not_sent(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();

        $this->assertBackWithRefusal($this->post('/admin/documents', ['title' => 'Rules', 'body' => 'Text.', 'audience' => 'certificationHolders', 'certificationId' => '', 'inMenu' => '1', 'idempotencyKey' => str_repeat('k', 32)]),
            '/admin/documents/new', 'Choose the certification whose holders can read the document.', 'document-certificationId');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents'));
    }

    public function test_a_refused_document_goes_back_to_its_form_in_the_apis_words_with_what_was_typed(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->respond('POST', '/api/v1/documents', 400, A::refusal('invalidArgument', 'A title holds no control character.', ['title' => 'Remove the control character.']));
        $sent = ['title' => 'Rules', 'body' => 'Kept text.', 'audience' => 'goodStandingOrGrace', 'inMenu' => '0', 'idempotencyKey' => str_repeat('k', 32)];

        $this->assertBackWithRefusal($this->post('/admin/documents', $sent), '/admin/documents/new', 'A title holds no control character.', 'document-title');
        $this->post('/admin/documents', $sent);
        $form = $this->get('/admin/documents/new')->assertSee('Kept text.')->assertSee('name="audience" value="goodStandingOrGrace" required checked', false);
        $this->assertDoesNotMatchRegularExpression('/type="checkbox" name="inMenu" value="1" checked/', (string) $form->getContent(), 'The tick is put back as it was sent.');
    }

    public function test_preview_draws_the_text_as_members_will_see_it_and_creates_nothing(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();

        $page = $this->post('/admin/documents', ['title' => 'Rules', 'body' => "## Tools\n- Wear [glasses](https://example.org/glasses)\n<script>alert('typed')</script> [no](javascript:alert(1))",
            'audience' => 'goodStanding', 'inMenu' => '1', 'idempotencyKey' => str_repeat('k', 32), 'preview' => '1']);

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('data-testid="pagePreview"', $html);
        $this->assertStringContainsString('<h4 class="mt-3">Tools', $html);
        $this->assertStringContainsString('<a href="https://example.org/glasses" rel="noopener noreferrer">glasses</a>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&#039;typed&#039;)&lt;/script&gt;', $html, 'A script typed into the text shows as text.');
        $this->assertStringNotContainsString("<script>alert('typed')", $html);
        $this->assertStringContainsString('[no](javascript:alert(1))', $html);
        $this->assertStringContainsString('name="idempotencyKey" value="'.str_repeat('k', 32).'"', $html, 'The form keeps its key, so a later save creates one document.');
        $this->assertStringContainsString('value="Rules"', $html);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents'));
    }

    public function test_a_document_in_the_menu_draws_its_text_its_files_who_can_read_it_and_where_it_is_shown_from_one_read(): void
    {
        $this->signInHolding(self::MANAGER);
        $body = "# Before you start\n<b>bold</b> *all*\nThe [rules](file:".A::id('rulesFile').') and ![the map](file:'.A::id('mapFile').') and [gone](file:'.A::id('goneFile').")\n";
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['body' => $body]));

        $page = $this->get('/admin/documents/'.A::id('page'));

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $form = InPlace::part($html, ShowDocument::FORM_PART);
        $this->assertStringContainsString('>Text</h3>', $form);
        $this->assertStringContainsString(e($body).'</textarea>', $form, 'The text stands in the editor as typed, markup and all, never drawn as markup.');
        $this->assertMatchesRegularExpression('#Version 3, saved <time#', InPlace::part($html, 'documentVersionLine'));
        $file = url('/admin/documents/'.A::id('page').'/files/');
        $this->assertStringContainsString('rules.pdf</a>', InPlace::part($html, 'documentFiles'));
        $page->assertSeeInOrder(['rules.pdf', 'PDF document', '1.5 KB', '[rules.pdf](file:'.A::id('rulesFile').')', 'map.png', 'PNG picture', '![map.png](file:'.A::id('mapFile').')']);
        $this->assertStringContainsString('Who can read it', $form);
        $this->assertMatchesRegularExpression('#name="audience" value="goodStanding"[^>]*checked#', $form);
        $this->assertStringNotContainsString('Shown to nobody', $form);
        $this->assertMatchesRegularExpression('#id="documentInMenu" name="inMenu" value="1" checked#', $form, 'Whether it is in the menu is a tick of the form.');
        $page->assertSee('href="'.url('/admin/documents/'.A::id('page').'/files/new').'" data-mh-modal data-mh-target="'.ShowDocument::FILES.'" data-testid="addFile"', false);
        $page->assertSee('data-testid="retirePage"', false)->assertDontSee('About it');
        $this->assertSame(2, substr_count($html, 'data-testid="removeFile"'));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/documents/'.A::id('page')));
    }

    public function test_a_document_not_in_the_menu_says_so_and_names_the_certification_whose_holders_can_read_it(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['inMenu' => false, 'audience' => ['set' => 'certificationHolders', 'record' => ['id' => A::id('lathe'), 'etag' => '"r3cc5f50ff39a829d2611cf64237eec05"', 'name' => 'Sample lathe']], 'audienceInUse' => false]));
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([self::certification('lathe', 'Sample lathe')]));

        $html = (string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent();

        $form = InPlace::part($html, ShowDocument::FORM_PART);
        $this->assertDoesNotMatchRegularExpression('#id="documentInMenu" name="inMenu" value="1" checked#', $form, 'The menu\'s tick is off.');
        $this->assertMatchesRegularExpression('#name="audience" value="certificationHolders"[^>]*checked#', $form);
        $this->assertMatchesRegularExpression('#selected(="")?>Sample lathe</option>#', $form);
        $this->assertStringContainsString('Shown to nobody', $form);
        $this->assertStringContainsString('The plan, role or certification it is for is gone. Choose who can read it.', $form);
    }

    public function test_a_deleted_document_says_so_lists_it_nowhere_and_offers_nothing_to_change(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['retiredAt' => A::MOMENT, 'files' => []]));

        $page = $this->get('/admin/documents/'.A::id('page'));

        $html = (string) $page->getContent();
        $this->assertStringContainsString('data-testid="retired"', InPlace::part($html, 'documentHead'));
        $page->assertSee('A deleted document holds no files.');
        $this->assertStringContainsString('A deleted document is listed nowhere.', InPlace::part($html, ShowDocument::FORM_PART));
        $this->assertMatchesRegularExpression('#name="audience" value="goodStanding"[^>]*checked#', $html);
        foreach (['addFile', 'retirePage'] as $testid) {
            $page->assertDontSee('data-testid="'.$testid.'"', false);
        }
    }

    public function test_edit_publishes_the_text_whole_as_a_version_with_the_tag_it_was_drawn_with_and_the_key_and_nothing_else(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['audience' => ['set' => 'roleHolders', 'record' => ['id' => A::id('goneRole'), 'etag' => '"re709c8dad125191697d6bd7c29d8ca06"', 'name' => 'Sample gone role']]]));
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::document(['version' => 4]));

        $sent = $this->patch('/admin/documents/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => "# Before you start\r\nRead *all* of it, twice.", 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)]);

        $sent->assertRedirect('/admin/documents/'.A::id('page'));
        $call = $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions')[0];
        $this->assertSame(['title' => 'Sample shop rules', 'body' => "# Before you start\nRead *all* of it, twice."], $call['body']);
        $this->assertSame(str_repeat('k', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->assertSame(self::TAG, $call['headers']['If-Match'] ?? null);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')), 'Edit changes the text alone.');
        $this->assertSame('Document saved', session('admin.done'));
    }

    public function test_edit_with_nothing_changed_sends_nothing(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $this->patch('/admin/documents/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => "# Before you start\nRead *all* of it.", 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)])
            ->assertRedirect('/admin/documents/'.A::id('page'));

        $this->assertSame('Nothing changed', session('admin.done'));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'));
    }

    public function test_a_save_over_a_change_made_since_is_drawn_on_the_page_in_the_servers_words_with_the_text_put_back_and_the_tag_it_was_sent_with(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 412, A::refusal('changedSinceRead', self::CHANGED));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::NEWER, 'version' => 4]));

        $this->patch('/admin/documents/'.A::id('page'), ['title' => 'New title', 'body' => 'My typed text.', 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)])
            ->assertRedirect('/admin/documents/'.A::id('page'));
        $form = $this->get('/admin/documents/'.A::id('page'));

        $form->assertOk()->assertSee(self::CHANGED)->assertSee('value="New title"', false);
        $this->assertStringContainsString("data-testid=\"documentBody\">\nMy typed text.</textarea>", (string) $form->getContent(), 'The text typed comes back in the editor.');
        $form->assertSee('href="'.url('/admin/documents/'.A::id('page')).'" target="_blank" rel="noopener" data-testid="openCurrentVersion">Open the current version</a>', false);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', InPlace::part((string) $form->getContent(), ShowDocument::FORM_PART), 'The form keeps the tag it was sent with.');
        $this->assertSame(self::TAG, $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions')[0]['headers']['If-Match'] ?? null);
    }

    public function test_after_a_save_over_a_change_made_since_saving_again_unchanged_is_refused_again_and_once_the_document_is_opened_again_it_saves(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([]));
        $typed = ['title' => 'New title', 'body' => 'My typed text.', 'idempotencyKey' => str_repeat('k', 32)];
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 412, A::refusal('changedSinceRead', self::CHANGED));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::NEWER, 'version' => 4]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::NEWER, 'version' => 4]));
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 412, A::refusal('changedSinceRead', self::CHANGED));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::NEWER, 'version' => 4]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::NEWER, 'version' => 4]));
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::document(['version' => 5]));

        $this->patch('/admin/documents/'.A::id('page'), [...$typed, 'etag' => self::TAG])->assertRedirect('/admin/documents/'.A::id('page'));
        $refused = (string) $this->get('/admin/documents/'.A::id('page'))->assertSee(self::CHANGED)->getContent();
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $refused);
        $this->patch('/admin/documents/'.A::id('page'), [...$typed, 'etag' => self::TAG])->assertRedirect('/admin/documents/'.A::id('page'));
        $this->get('/admin/documents/'.A::id('page'))->assertSee(self::CHANGED)->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $opened = $this->get('/admin/documents/'.A::id('page'))->assertDontSee(self::CHANGED);
        $opened->assertSee('<input type="hidden" name="etag" value="'.e(self::NEWER).'">', false);
        $this->patch('/admin/documents/'.A::id('page'), [...$typed, 'idempotencyKey' => str_repeat('m', 32), 'etag' => self::NEWER])->assertRedirect('/admin/documents/'.A::id('page'));

        $this->assertSame([self::TAG, self::TAG, self::NEWER], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions')),
            'Pressed again, the save is sent from the version opened and refused; only once opened again is it sent from the newer one.');
    }

    public function test_previewing_an_edit_draws_the_documents_own_pictures_and_keeps_the_tag_it_was_drawn_with(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::NEWER]));

        $this->patch('/admin/documents/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => '![map](file:'.A::id('mapFile').')', 'etag' => self::TAG, 'preview' => '1'])->assertRedirect('/admin/documents/'.A::id('page'));
        $page = $this->get('/admin/documents/'.A::id('page'));

        $page->assertOk()->assertSee('<img class="img-fluid rounded" src="'.url('/admin/documents/'.A::id('page').'/files/'.A::id('mapFile')).'" alt="map">', false);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', InPlace::part((string) $page->getContent(), ShowDocument::FORM_PART), 'Preview keeps the tag the form was sent with.');
        $page->assertSee('data-mh-record-changed', false);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'));
    }

    public function test_a_new_text_saved_goes_back_to_the_documents_page_with_its_head_and_its_text_as_saved(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url('/admin/documents/'.A::id('page'));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::NEWER, 'version' => 4, 'title' => 'Sample shop rules, revised', 'body' => 'Read it twice.']));
        $this->api->respond('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::document(['version' => 4]));

        $this->patch('/admin/documents/'.A::id('page'), ['title' => 'Sample shop rules, revised', 'body' => 'Read it twice.', 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)])
            ->assertRedirect($shown);
        $html = (string) $this->get($shown)->assertOk()->getContent();

        $this->assertStringContainsString('>Sample shop rules, revised</h1>', InPlace::part($html, 'documentHead'));
        $this->assertStringContainsString('Version 4, saved', InPlace::part($html, 'documentVersionLine'));
        $this->assertStringContainsString('Read it twice.</textarea>', InPlace::part($html, ShowDocument::FORM_PART));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Document saved</div>', $html);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::NEWER).'">', InPlace::part($html, 'documentHead'), 'Delete carries the new tag.');
        $this->assertStringNotContainsString(e(self::TAG), $html, 'No form of the page keeps the old tag.');
    }

    public function test_a_refused_list_of_certifications_is_drawn_in_the_servers_words_in_place_of_its_choices(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([self::plan('basicPlan', 'Sample basic')]));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('steward', 'Sample steward')]));
        $this->api->respond('GET', '/api/v1/certifications', 403, A::refusal('permissionMissing', 'You may not see the certifications.', [], 'certifications.certification.view'));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $html = (string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="audienceList-certificationHolders"[^>]*>.*You may not see the certifications\.#s', $html);
        $this->assertStringNotContainsString('id="document-certificationId"', $html, 'No list of certifications is drawn.');
        $this->assertStringContainsString('Sample basic', $html, 'The other lists are drawn as they are.');
    }

    public function test_an_edit_sent_without_its_tag_sends_nothing_and_is_drawn_as_the_server_would_with_the_fault_logged(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $this->assertBackWithRefusal($this->patch('/admin/documents/'.A::id('page'), ['title' => 'New title', 'body' => 'Text.', 'idempotencyKey' => str_repeat('k', 32)]),
            '/admin/documents/'.A::id('page'), 'Open it first, then save.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'));
        $this->assertTrue($log->has('error', RefusalsForPeople::UNTAGGED));
    }

    public function test_deleting_a_document_retires_it_and_goes_back_to_the_list(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('DELETE', '/api/v1/documents/'.A::id('page'), 200, self::document(['retiredAt' => A::MOMENT, 'files' => []]));

        $this->delete('/admin/documents/'.A::id('page'), ['etag' => self::TAG])->assertRedirect('/admin/documents');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/documents/'.A::id('page')));
        $this->assertSame(self::TAG, $this->api->callsTo('DELETE', '/api/v1/documents/'.A::id('page'))[0]['headers']['If-Match'] ?? null);
        $this->assertNull(session('admin.done'));
    }

    public function test_a_refused_delete_is_shown_on_the_page(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('DELETE', '/api/v1/documents/'.A::id('page'), 403, A::refusal('permissionMissing', 'You may not manage documents.', [], 'messages.document.delete'));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $this->from('/admin/documents/'.A::id('page'))->delete('/admin/documents/'.A::id('page'), ['etag' => self::TAG])->assertRedirect('/admin/documents/'.A::id('page'));
        $html = (string) $this->get('/admin/documents/'.A::id('page'))->assertSee('You may not manage documents.')->getContent();
        $refusals = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('[data-testid="refusal"][data-code="permissionMissing"]');
        $this->assertCount(1, $refusals);
        $this->assertTrue($refusals[0]?->hasAttribute('data-mh-notice') ?? false, 'It stands in no part a press redraws, so it is drawn as a notice.');
    }

    public function test_the_file_form_lists_the_files_a_name_replaces(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $form = $this->get('/admin/documents/'.A::id('page').'/files/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Add a file', 'To Sample shop rules', 'File', 'Name', 'Files the document has now', 'rules.pdf', 'map.png', 'Add file']);
        $form->assertSee('enctype="multipart/form-data"', false);
        $form->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
    }

    public function test_adding_a_file_puts_its_bytes_at_its_own_name_or_the_one_given(): void
    {
        $this->signInHolding(self::MANAGER);
        $pdf = "%PDF-1.7\nsample";
        $this->api->respond('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/Shop-rules-final.pdf', 200, self::file('newFile', 'Shop-rules-final.pdf', 'pdf'));
        $this->api->respond('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/rules.pdf', 200, self::file('rulesFile', 'rules.pdf', 'pdf'));

        $this->post('/admin/documents/'.A::id('page').'/files', ['name' => '', 'etag' => self::TAG, 'file' => UploadedFile::fake()->createWithContent('Shop rules (final).pdf', $pdf)])
            ->assertRedirect('/admin/documents/'.A::id('page'));
        $this->assertNull(session('admin.done'));
        $this->post('/admin/documents/'.A::id('page').'/files', ['name' => 'rules.pdf', 'etag' => self::TAG, 'file' => UploadedFile::fake()->createWithContent('other.pdf', $pdf)]);

        $this->assertSame($pdf, $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/Shop-rules-final.pdf')[0]['body']);
        $replaced = $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/rules.pdf')[0];
        $this->assertSame([$pdf, self::TAG], [$replaced['body'], $replaced['headers']['If-Match'] ?? null], 'A file put at a name the document has goes with the tag the form was drawn with.');
    }

    public function test_a_file_form_with_no_file_or_a_bad_name_is_not_sent(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $this->assertBackWithRefusal($this->post('/admin/documents/'.A::id('page').'/files', ['name' => 'rules.pdf']), '/admin/documents/'.A::id('page').'/files/new', 'Choose a file to add.', 'pageFile-file');
        $this->post('/admin/documents/'.A::id('page').'/files', ['name' => '../rules', 'file' => UploadedFile::fake()->createWithContent('rules.pdf', 'bytes')])
            ->assertRedirect('/admin/documents/'.A::id('page').'/files/new');
        $this->get('/admin/documents/'.A::id('page').'/files/new')->assertSee('Give the file a name of letters')->assertSee('value="../rules"', false);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/rules'));
    }

    public function test_a_refused_file_goes_back_to_its_form_in_the_apis_words(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/page.html', 422, A::refusal('fileRefused', 'A document takes pictures, PDF documents, plain text and CSV files.'));

        $this->assertBackWithRefusal($this->post('/admin/documents/'.A::id('page').'/files', ['name' => '', 'etag' => self::TAG, 'file' => UploadedFile::fake()->createWithContent('page.html', '<html></html>')]),
            '/admin/documents/'.A::id('page').'/files/new', 'A document takes pictures, PDF documents, plain text and CSV files.');
    }

    public function test_remove_in_place_redraws_the_files_and_the_text_and_a_refusal_stands_in_the_files_card(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url('/admin/documents/'.A::id('page'));
        $this->api->respond('DELETE', '/api/v1/documents/'.A::id('page').'/files/'.A::id('rulesFile'), 204, null);
        $this->api->respond('DELETE', '/api/v1/documents/'.A::id('page').'/files/'.A::id('mapFile'), 403, A::refusal('permissionMissing', 'You may not manage documents.', [], 'messages.document.edit'));

        $this->call('DELETE', '/admin/documents/'.A::id('page').'/files/'.A::id('rulesFile'), [], [], [], InPlace::pressed(ShowDocument::FILES, $shown))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $shown);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['version' => 4, 'files' => [self::file('mapFile', 'map.png', 'png')]]));
        $removed = (string) $this->get($shown, InPlace::read(ShowDocument::FILES))->assertOk()->getContent();
        $this->call('DELETE', '/admin/documents/'.A::id('page').'/files/'.A::id('mapFile'), [], [], [], InPlace::pressed(ShowDocument::FILES, $shown))->assertRedirect($shown);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['files' => [self::file('mapFile', 'map.png', 'png')]]));
        $refused = (string) $this->get($shown, InPlace::read(ShowDocument::FILES))->assertOk()->getContent();

        $files = InPlace::part($removed, 'documentFiles');
        $this->assertStringNotContainsString('rules.pdf', $files);
        $this->assertSame(1, substr_count($files, 'data-testid="removeFile"'));
        $this->assertStringContainsString('Version 4, saved', InPlace::part($removed, 'documentVersionLine'));
        $this->assertStringNotContainsString('data-testid="done"', $removed);
        $this->assertMatchesRegularExpression('#You may not manage documents\..*data-testid="pageFile"#s', InPlace::part($refused, 'documentFiles'), 'The refusal stands in the files\' card, above the rows.');
        $this->assertStringNotContainsString('data-mh-notice', InPlace::part($refused, 'documentFiles'));
    }

    public function test_a_file_added_in_the_modal_closes_into_the_files_redrawn(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url('/admin/documents/'.A::id('page'));
        $this->api->respond('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/plan.pdf', 200, self::file('planFile', 'plan.pdf', 'pdf'));

        $this->call('POST', '/admin/documents/'.A::id('page').'/files', ['name' => '', 'etag' => self::TAG], [], ['file' => UploadedFile::fake()->createWithContent('plan.pdf', "%PDF-1.7\nsample")], InPlace::fromModal($shown))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $shown);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['files' => [self::file('planFile', 'plan.pdf', 'pdf')]]));
        $html = (string) $this->get($shown, InPlace::read(ShowDocument::FILES))->assertOk()->getContent();

        $this->assertStringContainsString('plan.pdf', InPlace::part($html, 'documentFiles'));
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_delete_is_a_page_of_its_own(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $html = (string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent();

        $this->assertStringContainsString('action="'.url('/admin/documents/'.A::id('page')).'" data-mh-page >', $html);
    }

    public function test_a_file_as_a_version_held_it_is_given_through_the_version_as_an_attachment(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respondWithFile('GET', '/api/v1/documents/'.A::id('page').'/versions/2/files/'.A::id('mapFile'), "\x89PNG\r\n\x1a\nold map", 'image/png', 'map.png');

        $picture = $this->get('/admin/documents/'.A::id('page').'/versions/2/files/'.A::id('mapFile'));

        $picture->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('Content-Disposition', 'attachment; filename="map.png"');
        $this->assertSame("\x89PNG\r\n\x1a\nold map", $picture->getContent());
        $this->assertStringContainsString('no-store', (string) $picture->headers->get('Cache-Control'));
    }

    public function test_a_file_is_given_as_an_attachment_and_never_as_a_page(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respondWithFile('GET', '/api/v1/documents/'.A::id('page').'/files/'.A::id('rulesFile'), '<html><script>alert(1)</script></html>', 'text/html', 'rules.html');
        $this->api->respondWithFile('GET', '/api/v1/documents/'.A::id('page').'/files/'.A::id('mapFile'), "\x89PNG\r\n\x1a\nmap", 'image/png', 'map.png');

        $file = $this->get('/admin/documents/'.A::id('page').'/files/'.A::id('rulesFile'));
        $picture = $this->get('/admin/documents/'.A::id('page').'/files/'.A::id('mapFile'));

        $file->assertOk()->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('Content-Disposition', 'attachment; filename="rules.html"');
        $this->assertStringContainsString('no-store', (string) $file->headers->get('Cache-Control'));
        $picture->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_the_page_draws_its_overview_and_its_versions_under_its_head_read_together(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page').'/versions', 200, A::list([
            self::version(1, ['files' => [['id' => A::id('rulesFile'), 'name' => 'rules.pdf', 'type' => 'pdf', 'sizeBytes' => 900]]]),
            self::version(2, ['madeByPersonId' => null, 'madeByIntegrationKey' => ['id' => A::id('key'), 'etag' => '"r563acde3a50074ecdd337f66c5bcf70c"', 'name' => 'Sample Key']]),
        ], 'moreVersions'));

        $page = $this->get('/admin/documents/'.A::id('page'));

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $head = InPlace::part($html, 'documentHead');
        $this->assertStringContainsString('<a href="#documentDetailsSection" id="documentDetailsSectionTab" role="tab" aria-controls="documentDetailsSection" aria-selected="true" data-mh-record-link="documentDetailsSection">Details', $head);
        $this->assertStringContainsString('<a href="#documentFilesSection" id="documentFilesSectionTab" role="tab" aria-controls="documentFilesSection" aria-selected="false" data-mh-record-link="documentFilesSection">Files', $head);
        $this->assertStringContainsString('<a href="#documentVersions" id="documentVersionsTab" role="tab" aria-controls="documentVersions" aria-selected="false" data-mh-record-link="documentVersions">Versions', $head);
        $this->assertStringNotContainsString('mh-tabs', $html, 'A record\'s page has no tabs.');
        $page->assertSeeInOrder(['id="documentDetailsSection"', 'data-testid="pageBody"', 'id="documentFilesSection"', 'id="documentVersions"', 'The document stands at version 3.', 'Version', 'Title', 'Files', 'Made by', 'Saved'], false);
        $versions = InPlace::part($html, ShowDocument::VERSIONS);
        $this->assertStringContainsString('Version 1', $versions);
        $this->assertStringContainsString('Sample Key', $versions);
        $this->assertStringContainsString('href="'.url('/admin/documents/'.A::id('page').'/versions/1').'"', $versions);
        $this->assertStringContainsString('href="'.url('/admin/people/'.A::id('writer')).'"', $versions);
        $this->assertStringContainsString('href="'.url('/admin/documents/'.A::id('page').'?cursor=moreVersions').'" rel="next" data-testid="nextPage" data-mh-target="'.ShowDocument::VERSIONS.'"', $versions);
        $this->assertSame([['readOrganization', 'readDocument'], ['listPlans', 'listRoles', 'listCertifications']], $this->api->sentTogether,
            'The document is read with its versions included, and the lists Who can read it is chosen from in the next round.');
        $this->assertSame('versions', $this->api->callsTo('GET', '/api/v1/documents/'.A::id('page'))[0]['query']['include'] ?? null);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/documents/'.A::id('page').'/versions'), 'No list is read for the first page.');
    }

    public function test_delete_is_offered_on_a_version_nobody_signed_and_drawn_disabled_with_why_on_a_signed_and_the_current_one(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url('/admin/documents/'.A::id('page'));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page').'/versions', 200, A::list([self::version(1, ['signed' => true]), self::version(2, ['signed' => false]), self::version(3, ['signed' => false])]));
        $this->api->respond('DELETE', '/api/v1/documents/'.A::id('page').'/versions/2', 204, null);

        $versions = InPlace::part((string) $this->get($shown)->assertOk()->getContent(), ShowDocument::VERSIONS);
        $this->call('DELETE', '/admin/documents/'.A::id('page').'/versions/2', [], [], [], InPlace::pressed(ShowDocument::VERSIONS, $shown))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $shown);

        $this->assertMatchesRegularExpression('#disabled="" title="Signed" data-testid="deleteVersion">Delete#', $versions);
        $this->assertMatchesRegularExpression('#disabled="" title="Current" data-testid="deleteVersion">Delete#', $versions);
        $this->assertStringContainsString('action="'.url('/admin/documents/'.A::id('page').'/versions/2').'"', $versions);
        $this->assertSame(1, substr_count($versions, 'data-mh-confirm-action=""'), 'Only version 2 can be deleted.');
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/documents/'.A::id('page').'/versions/2'));
    }

    public function test_versions_before_the_current_one_and_the_three_before_it_fold_under_show_older(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['version' => 6]));
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page').'/versions', 200, A::list(array_map(static fn (int $number): array => self::version($number), range(1, 6))));

        $versions = InPlace::part((string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent(), ShowDocument::VERSIONS);

        $folded = strpos($versions, 'data-testid="olderVersions"');
        $inView = strpos($versions, 'aria-label="Versions"');
        $this->assertIsInt($folded);
        $this->assertIsInt($inView);
        $older = substr($versions, $folded, $inView - $folded);
        $after = substr($versions, $inView);
        $this->assertMatchesRegularExpression('#^data-testid="olderVersions">\s*<summary[^>]*>Show older versions \(2\)</summary>.*Version 1<.*Version 2<#s', $older);
        $this->assertStringNotContainsString('Version 3<', $older);
        foreach ([3, 4, 5, 6] as $number) {
            $this->assertStringContainsString('Version '.$number.'<', $after, 'Version '.$number.' stays in view.');
        }
        $this->assertStringNotContainsString('Version 2<', $after);
    }

    public function test_the_versions_pager_reads_a_later_page_on_the_pages_own_address(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page').'/versions', 200, ['previousCursor' => 'firstVersions'] + A::list([self::version(2)]));

        $page = $this->get('/admin/documents/'.A::id('page').'?cursor=moreVersions');

        self::assertAdminPage($page);
        $this->assertSame('moreVersions', $this->api->callsTo('GET', '/api/v1/documents/'.A::id('page').'/versions')[0]['query']['cursor'] ?? null);
        $versions = InPlace::part((string) $page->getContent(), ShowDocument::VERSIONS);
        $this->assertStringContainsString('href="'.url('/admin/documents/'.A::id('page')).'" data-mh-target="'.ShowDocument::VERSIONS.'"', $versions, 'The pager leads back to the first page.');
        $this->assertStringContainsString('href="'.url('/admin/documents/'.A::id('page').'?cursor=firstVersions').'" rel="prev"', $versions);
    }

    public function test_the_versions_tabs_address_is_gone(): void
    {
        $this->signInHolding(self::MANAGER);

        $this->get('/admin/documents/'.A::id('page').'/versions')->assertNotFound();
    }

    public function test_versions_not_given_are_said_in_their_card_and_the_overview_stands(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page').'/versions', 503, A::refusal('unavailable', 'The member system is busy. Try again in a moment.'));

        $page = $this->get('/admin/documents/'.A::id('page'));

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('This could not be read just now.', InPlace::part($html, ShowDocument::VERSIONS), 'Offered and not given, the include is said in its card.');
        $this->assertStringContainsString('data-testid="pageBody"', $html);
    }

    public function test_a_version_is_read_only_and_draws_every_file_it_held_through_the_version(): void
    {
        $this->signInHolding(self::MANAGER);
        $body = '![old map](file:'.A::id('mapFile').') and [rules](file:'.A::id('rulesFile').")\n";
        $this->api->respond('GET', '/api/v1/documents/'.A::id('page').'/versions/2', 200, self::version(2, ['body' => $body, 'files' => [
            ['id' => A::id('rulesFile'), 'name' => 'rules.pdf', 'type' => 'pdf', 'sizeBytes' => 900],
            ['id' => A::id('mapFile'), 'name' => 'map.png', 'type' => 'png', 'sizeBytes' => 2500000],
        ]]));

        $this->api->respond('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $page = $this->get('/admin/documents/'.A::id('page').'/versions/2');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['Back to Versions', 'Previous result: Version 1', 'Next result: Version 3', '2 of 3', 'Sample shop rules, version 2', 'Saved', 'the person who made it']);
        $page->assertDontSee('Shown to');
        $versionFiles = url('/admin/documents/'.A::id('page').'/versions/2/files');
        $this->assertStringContainsString('<img class="img-fluid rounded" src="'.$versionFiles.'/'.A::id('mapFile').'" alt="old map">', $html, 'A picture is drawn as the version held it.');
        $this->assertStringContainsString('<a href="'.$versionFiles.'/'.A::id('rulesFile').'" download>rules</a>', $html);
        $this->assertStringNotContainsString('/admin/documents/'.A::id('page').'/files/', $html, 'Nothing of the version is fetched from the document as it stands.');
        $page->assertSeeInOrder(['rules.pdf', 'PDF document', '900 bytes', 'map.png', 'PNG picture', '2.5 MB']);
        $page->assertSee('href="'.url('/admin/documents/'.A::id('page').'/versions/1').'"', false)->assertSee('href="'.url('/admin/documents/'.A::id('page').'/versions/3').'"', false);
        $page->assertSee('href="'.url('/admin/documents/'.A::id('page')).'#documentVersions"', false);
        foreach (['<form', 'data-mh-modal '] as $offer) {
            $this->assertStringNotContainsString($offer.' class="mh-modal__form"', $html, 'A version offers nothing to change.');
        }
    }
}
