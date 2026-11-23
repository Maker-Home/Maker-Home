<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Documents\ShowDocument;
use App\Http\Middleware\AnswerModal;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Admin\AdminMenuGroup;
use App\Support\SignIn\TokenGrant;
use Illuminate\Http\UploadedFile;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;

/**
 * The admin's screens for documents (docs/design.md CNT-1 to CNT-4, CNT-7, SEC-19), with the client faked:
 * the Documents screen with each document's audience, whether it is in the menu, its version and status,
 * and the menu entry; the old addresses under /admin/pages, each a permanent redirect; the form that
 * creates a document, with its idempotency key, its audience, its tick for the menu and Preview; a
 * document's page, its four cards for a document in the menu, one not, and a deleted one; Edit, which
 * publishes the text alone as a version; every form that changes the document, sending the version tag it
 * was drawn with, a save over a change made since drawn in place with what was typed put back, and a form
 * without its tag sending nothing; Change, which sets who can read it alone, the holders of a
 * certification among the choices; Add to the menu and Remove from the menu, each in place; Delete; a file
 * added, saved and removed; and its versions, each read only.
 */
final class DocumentsScreensTest extends AdminScreenTestCase
{
    /** The permissions of a person who looks after documents. */
    private const array MANAGER = ['messages.document.viewAll', 'messages.document.manage'];

    /** The header the modal's script sends with a form. */
    private const array FROM_MODAL = [AnswerModal::HEADER => '1'];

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
        return ['id' => A::id('page'), 'etag' => '"rfc7b2ede966456b3d0dbb0385a735411"', 'title' => 'Sample shop rules', 'body' => "# Before you start\nRead *all* of it.\n",
            'audience' => ['set' => 'goodStanding', 'recordId' => null], 'inMenu' => true, 'signing' => null, 'version' => 3, 'changedAt' => A::MOMENT, 'retiredAt' => null,
            'linkAddress' => null, 'yours' => ['mayChange' => true], 'audienceInUse' => true,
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
        return ['id' => A::id($word), 'etag' => '"r1d190318e149f56aeb7c0ee36f745618"', 'title' => $title, 'audience' => $audience, 'audienceInUse' => true, 'inMenu' => true, 'signing' => null, 'version' => 1, 'changedAt' => A::MOMENT, 'retiredAt' => null,
            'linkAddress' => null, 'yours' => ['mayChange' => true], ...$fields];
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
            'gracePeriodSeconds' => 1209600, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'areas' => [], 'hours' => []];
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
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'course' => null, 'refresherCourse' => null,
            'grantedByHand' => true, 'removesFromCourseChannel' => false, 'levels' => ['members' => 'none', 'money' => 'none', 'events' => 'none', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'], 'permissionsApart' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => $retiredAt, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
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
        return ['etag' => '"r9572fed0021ead92f75d748c8cbc6d01"', 'documentId' => A::id('page'), 'number' => $number, 'title' => 'Sample shop rules', 'body' => "Read it.\n", 'bodyFormat' => 'marks', 'linkAddress' => null, 'pdf' => null,
            'files' => [], 'madeByPersonId' => A::id('writer'), 'signAgainBy' => null, 'createdAt' => A::MOMENT, ...$fields];
    }

    /** Answer the three lists the audience choice is made from. */
    private function answerChoices(): void
    {
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([self::plan('basicPlan', 'Sample basic')]));
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([A::role('steward', 'Sample steward')]));
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([self::certification('lathe', 'Sample lathe'), self::certification('oldSaw', 'Sample old saw', A::MOMENT)]));
    }

    public function test_each_old_address_answers_a_permanent_redirect_to_its_new_one_with_its_parameters_and_its_query(): void
    {
        $moved = [
            '/admin/pages' => '/admin/documents',
            '/admin/pages?cursor=nextPages' => '/admin/documents?cursor=nextPages',
            '/admin/pages/new' => '/admin/documents/new',
            '/admin/pages/'.A::id('page') => '/admin/documents/'.A::id('page'),
            '/admin/pages/'.A::id('page').'/versions?cursor=more' => '/admin/documents/'.A::id('page').'/versions?cursor=more',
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

    public function test_the_list_names_each_documents_audience_whether_it_is_in_the_menu_its_version_and_status(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([
            self::heading('rules', 'Sample shop rules', ['set' => 'onPlan', 'recordId' => A::id('basicPlan')]),
            self::heading('lathe', 'Sample lathe notes', ['set' => 'certificationHolders', 'recordId' => A::id('lathe')], ['inMenu' => false]),
            self::heading('stewards', 'Sample steward notes', ['set' => 'roleHolders', 'recordId' => A::id('goneRole')], ['audienceInUse' => false]),
            self::heading('old', 'Sample old page', null, ['retiredAt' => A::MOMENT]),
        ], 'nextPages'));
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([self::plan('basicPlan', 'Sample basic')]));
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([self::certification('lathe', 'Sample lathe')]));

        $page = $this->get('/admin/documents');

        self::assertAdminPage($page);
        self::assertMenuEntryIn($page, 'Documents', AdminMenuGroup::SetUp->label());
        $page->assertSeeInOrder(['Documents', 'Text and files for members or for everyone. Every change is kept as a version.', 'Create document', 'Every document']);
        $page->assertSeeInOrder(['Title', 'Who can read it', 'In the menu', 'Version', 'Last updated', 'Status']);
        $page->assertSeeInOrder(['Sample shop rules', 'Members on the plan Sample basic', 'Yes', 'Version 1', 'Shown']);
        $page->assertSeeInOrder(['Sample lathe notes', 'Holders of the certification Sample lathe', 'No', 'Version 1', 'Shown']);
        $page->assertSeeInOrder(['Sample steward notes', 'People who hold a role', 'Yes', 'Shown to nobody', 'The plan, role or certification it is for is gone. Change who can read it.']);
        $page->assertSeeInOrder(['Sample old page', 'Everyone', 'Deleted']);
        $page->assertSee('href="'.url('/admin/documents/'.A::id('rules')).'"', false);
        $page->assertSee('href="'.url('/admin/documents/new').'" data-mh-modal data-mh-page data-testid="createPage"', false);
        $page->assertSee('href="'.url('/admin/documents?cursor=nextPages').'"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/documents'));
    }

    public function test_the_list_asks_no_plan_role_or_certification_where_no_document_names_one(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([self::heading('rules', 'Sample shop rules', ['set' => 'goodStanding', 'recordId' => null])]));

        $this->get('/admin/documents')->assertOk()->assertSee('Members in good standing');

        $this->assertSame([], [...$this->api->callsTo('GET', '/api/v1/plans'), ...$this->api->callsTo('GET', '/api/v1/roles'), ...$this->api->callsTo('GET', '/api/v1/certifications')]);
    }

    public function test_a_person_who_may_only_read_documents_is_shown_each_change_disabled(): void
    {
        $this->signInHolding(['messages.document.viewAll']);
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['yours' => ['mayChange' => false]]));

        $list = $this->get('/admin/documents');
        $page = $this->get('/admin/documents/'.A::id('page'));

        self::assertMenuOffers($list, 'Documents');
        $list->assertSee('No document yet.');
        self::assertControlDisabled($list, 'createPage');
        self::assertControlDisabled($list, 'createFirstPage');
        foreach (['editPage', 'addFile', 'retirePage', 'removeFile', 'changeAudience', 'changeMenu'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        $html = (string) $page->getContent();
        InPlace::assertDisabledIn(InPlace::part($html, 'documentText'), 'editPage');
        InPlace::assertDisabledIn(InPlace::part($html, 'documentAudience'), 'changeAudience');
        InPlace::assertDisabledIn(InPlace::part($html, 'documentMenu'), 'changeMenu');
        $page->assertSee('Remove from the menu');
        $page->assertSee('href="'.url('/admin/documents/'.A::id('page').'/versions').'" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab', false);
        $this->assertControlsDisabledNotLeftOut('/admin/documents', [PermissionKey::MessagesDocumentViewAll], function (): void {
            $this->api->answer('GET', '/api/v1/documents', 200, A::list([]));
        });
        $this->assertControlsDisabledNotLeftOut('/admin/documents/'.A::id('page'), [PermissionKey::MessagesDocumentViewAll], function (): void {
            $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        });
    }

    public function test_a_person_who_may_not_read_every_document_is_not_offered_them_and_is_refused_in_the_right_words(): void
    {
        $this->signInHolding(['members.person.list']);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([self::heading('rules', 'Sample shop rules', null)]));
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        foreach (['/admin/documents', '/admin/documents/'.A::id('page'), '/admin/documents/'.A::id('page').'/edit', '/admin/documents/'.A::id('page').'/audience', '/admin/documents/'.A::id('page').'/versions'] as $path) {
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
        $this->api->fallback('GET', '/api/v1/tokens/current', 200, ['rolePowersLive' => false] + A::currentToken($this->personId, $this->sessionId, self::MANAGER));
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([self::heading('rules', 'Sample shop rules', null)]));
        // While the role's powers do not count, the server answers that the person may change nothing.
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['yours' => ['mayChange' => false]]));
        $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());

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
        $form->assertSeeInOrder(['Create document', 'Title', 'Body', 'Marks the body may use', '# Heading', '- Item', '*text*', 'Who can read it',
            'Everyone', 'Members in good standing', 'Members on one plan', 'People who hold one role', 'Holders of one certification',
            'Plan', 'Sample basic', 'Role', 'Sample steward', 'Certification', 'Sample lathe', 'Show it in the menu', 'Preview', 'Create document']);
        $form->assertDontSee('Sample old saw');
        $form->assertSee('name="audience" value="goodStanding" checked', false);
        $form->assertSee('data-mh-shown-when="audience:certificationHolders"', false);
        $this->assertMatchesRegularExpression('/<input type="hidden" name="inMenu" value="0">\s*<label class="form-check">\s*<input class="form-check-input" type="checkbox" name="inMenu" value="1" checked/', (string) $form->getContent(), 'The tick starts ticked.');
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', (string) $form->getContent());
        $form->assertDontSee('name="etag"', false)->assertDontSee('data-testid="pagePreview"', false);
    }

    public function test_creating_a_document_sends_its_fields_in_the_menu_by_default_with_the_key_and_goes_to_its_page(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('POST', '/api/v1/documents', 201, self::document(['version' => 1, 'files' => []]));

        $sent = $this->post('/admin/documents', ['title' => 'Sample shop rules', 'body' => "# Before you start\r\nRead it.", 'audience' => 'onPlan',
            'planId' => A::id('basicPlan'), 'roleId' => A::id('steward'), 'inMenu' => '1', 'idempotencyKey' => str_repeat('k', 32)]);

        $sent->assertRedirect('/admin/documents/'.A::id('page'));
        $call = $this->api->callsTo('POST', '/api/v1/documents')[0];
        $this->assertSame(['title' => 'Sample shop rules', 'audience' => ['set' => 'onPlan', 'recordId' => A::id('basicPlan')], 'body' => "# Before you start\nRead it.", 'inMenu' => true], $call['body']);
        $this->assertSame(str_repeat('k', 32), $call['headers']['Idempotency-Key']);
        $this->assertSame('The document was created.', session('admin.done'));
    }

    public function test_a_document_unticked_is_created_off_the_menu_and_one_for_everyone_with_no_audience(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('POST', '/api/v1/documents', 201, self::document(['audience' => null, 'inMenu' => false, 'files' => []]));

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
        $this->api->answer('POST', '/api/v1/documents', 400, A::refusal('malformed', 'A title holds no control character.', ['title' => 'Remove the control character.']));
        $sent = ['title' => 'Rules', 'body' => 'Kept text.', 'audience' => 'goodStandingOrGrace', 'inMenu' => '0', 'idempotencyKey' => str_repeat('k', 32)];

        $this->assertBackWithRefusal($this->post('/admin/documents', $sent), '/admin/documents/new', 'A title holds no control character.', 'document-title');
        $this->post('/admin/documents', $sent);
        $form = $this->get('/admin/documents/new')->assertSee('Kept text.')->assertSee('name="audience" value="goodStandingOrGrace" checked', false);
        $this->assertDoesNotMatchRegularExpression('/type="checkbox" name="inMenu" value="1" checked/', (string) $form->getContent(), 'The tick is put back as it was sent.');
    }

    public function test_preview_draws_the_text_as_members_will_see_it_and_creates_nothing(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();

        $page = $this->post('/admin/documents', ['title' => 'Rules', 'body' => "## Tools\n- Wear [glasses](https://example.org/glasses)\n<script>alert('typed')</script> [no](javascript:alert(1))",
            'audience' => 'goodStanding', 'inMenu' => '1', 'idempotencyKey' => str_repeat('k', 32), 'preview' => '1'], self::FROM_MODAL);

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('data-mh-modal-body', $html, 'The modal shows the preview in place of the form.');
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
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['body' => $body]));

        $page = $this->get('/admin/documents/'.A::id('page'));

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $text = InPlace::part($html, 'documentText');
        $this->assertStringContainsString('>Text</h2>', $text);
        $this->assertStringContainsString('<h3 class="mt-3">Before you start', $text);
        $this->assertStringContainsString('&lt;b&gt;bold&lt;/b&gt; <em>all</em>', $text, 'Markup typed shows as text.');
        $file = url('/admin/documents/'.A::id('page').'/files/');
        $this->assertStringContainsString('<a href="'.$file.'/'.A::id('rulesFile').'" download>rules</a>', $html);
        $this->assertStringContainsString('<img class="img-fluid rounded" src="'.$file.'/'.A::id('mapFile').'" alt="the map">', $html);
        $this->assertStringContainsString('[gone](file:'.A::id('goneFile').')', $text, 'A file that is not the document\'s shows as typed.');
        $this->assertMatchesRegularExpression('#Version 3, saved <time#', $text);
        $this->assertStringContainsString('data-mh-target="'.ShowDocument::TEXT.'" data-testid="editPage">Edit</a>', $text);
        $this->assertStringContainsString('href="'.url('/admin/documents/'.A::id('page').'/edit').'" data-mh-modal data-mh-target="'.ShowDocument::TEXT.'" data-testid="editPage"', $html);
        $page->assertSeeInOrder(['rules.pdf', 'PDF document', '1.5 KB', '[rules.pdf](file:'.A::id('rulesFile').')', 'map.png', 'PNG picture', '![map.png](file:'.A::id('mapFile').')']);
        $audience = InPlace::part($html, 'documentAudience');
        $this->assertStringContainsString('Who can read it', $audience);
        $this->assertStringContainsString('Members in good standing', $audience);
        $this->assertStringNotContainsString('Shown to nobody', $audience);
        $this->assertStringContainsString('data-mh-target="'.ShowDocument::AUDIENCE.'" data-testid="changeAudience">Change</a>', $audience);
        $this->assertStringContainsString('href="'.url('/admin/documents/'.A::id('page').'/audience').'" data-mh-modal data-mh-target="'.ShowDocument::AUDIENCE.'" data-testid="changeAudience">Change</a>', $html);
        $menu = InPlace::part($html, 'documentMenu');
        $this->assertStringContainsString('In the menu, on Documents.', $menu);
        $this->assertStringContainsString('action="'.url('/admin/documents/'.A::id('page').'/menu').'" data-mh-target="'.ShowDocument::MENU.'"', $menu);
        $this->assertMatchesRegularExpression('#name="inMenu" value="0">\s*<button type="submit" class="btn btn-outline-primary btn-sm">Remove from the menu</button>#', $menu);
        $page->assertSee('href="'.url('/admin/documents/'.A::id('page').'/files/new').'" data-mh-modal data-mh-target="'.ShowDocument::FILES.'" data-testid="addFile"', false);
        $page->assertSee('data-testid="retirePage"', false)->assertDontSee('About it');
        $this->assertSame(2, substr_count($html, 'data-testid="removeFile"'));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/documents/'.A::id('page')));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans'), 'An audience that names no plan reads none.');
    }

    public function test_a_document_not_in_the_menu_offers_to_add_it_and_names_the_certification_whose_holders_can_read_it(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['inMenu' => false, 'audience' => ['set' => 'certificationHolders', 'recordId' => A::id('lathe')], 'audienceInUse' => false]));
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([self::certification('lathe', 'Sample lathe')]));

        $html = (string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent();

        $menu = InPlace::part($html, 'documentMenu');
        $this->assertStringContainsString('Not in the menu.', $menu);
        $this->assertMatchesRegularExpression('#name="inMenu" value="1">\s*<button type="submit" class="btn btn-outline-primary btn-sm">Add to the menu</button>#', $menu);
        $audience = InPlace::part($html, 'documentAudience');
        $this->assertStringContainsString('Holders of the certification Sample lathe', $audience);
        $this->assertStringContainsString('Shown to nobody', $audience);
        $this->assertStringContainsString('The plan, role or certification it is for is gone. Change who can read it.', $audience);
    }

    public function test_a_deleted_document_says_so_lists_it_nowhere_and_offers_nothing_to_change(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['retiredAt' => A::MOMENT, 'files' => []]));

        $page = $this->get('/admin/documents/'.A::id('page'));

        $html = (string) $page->getContent();
        $this->assertStringContainsString('data-testid="retired"', InPlace::part($html, 'documentHead'));
        $page->assertSee('A deleted document holds no files.');
        $this->assertStringContainsString('A deleted document is listed nowhere.', InPlace::part($html, 'documentMenu'));
        $this->assertStringContainsString('Members in good standing', InPlace::part($html, 'documentAudience'));
        foreach (['editPage', 'addFile', 'retirePage', 'changeAudience', 'changeMenu'] as $testid) {
            $page->assertDontSee('data-testid="'.$testid.'"', false);
        }
    }

    public function test_the_edit_form_asks_the_title_and_the_body_alone_with_its_version_and_its_files_marks(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $form = $this->get('/admin/documents/'.A::id('page').'/edit');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Edit Sample shop rules', 'Title', 'Body', 'Marks the body may use', 'Its files, with the mark for each', 'Preview', 'Save']);
        $form->assertSee('value="Sample shop rules"', false)->assertSee('Read *all* of it.');
        $form->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false)->assertSee('Saving keeps the document as version 4.');
        $form->assertSee('[rules.pdf](file:'.A::id('rulesFile').')')->assertSee('![map.png](file:'.A::id('mapFile').')');
        $form->assertSee('name="idempotencyKey"', false);
        $form->assertDontSee('name="audience"', false)->assertDontSee('name="inMenu"', false)->assertDontSee('Who can read it');
        $this->assertSame([], [...$this->api->callsTo('GET', '/api/v1/plans'), ...$this->api->callsTo('GET', '/api/v1/roles'), ...$this->api->callsTo('GET', '/api/v1/certifications')], 'Edit offers no audience, so it reads no list of one.');
    }

    public function test_edit_publishes_the_text_whole_as_a_version_with_the_tag_it_was_drawn_with_and_the_key_and_nothing_else(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['audience' => ['set' => 'roleHolders', 'recordId' => A::id('goneRole')]]));
        $this->api->answer('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::document(['version' => 4]));

        $sent = $this->patch('/admin/documents/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => "# Before you start\r\nRead *all* of it, twice.", 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)]);

        $sent->assertRedirect('/admin/documents/'.A::id('page'));
        $call = $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions')[0];
        $this->assertSame(['title' => 'Sample shop rules', 'body' => "# Before you start\nRead *all* of it, twice."], $call['body']);
        $this->assertSame(str_repeat('k', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->assertSame(self::TAG, $call['headers']['If-Match'] ?? null);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')), 'Edit changes the text alone.');
        $this->assertSame('The document was saved as version 4.', session('admin.done'));
    }

    public function test_edit_with_nothing_changed_sends_nothing(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $this->patch('/admin/documents/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => "# Before you start\nRead *all* of it.", 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)])
            ->assertRedirect('/admin/documents/'.A::id('page'));

        $this->assertSame('Nothing was changed.', session('admin.done'));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'));
    }

    public function test_a_save_over_a_change_made_since_is_drawn_in_the_modal_in_the_servers_words_with_the_text_put_back_and_the_tag_it_was_sent_with(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url('/admin/documents/'.A::id('page'));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->answer('POST', '/api/v1/documents/'.A::id('page').'/versions', 412, A::refusal('changedSinceRead', self::CHANGED));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::NEWER, 'version' => 4]));

        $this->call('PATCH', '/admin/documents/'.A::id('page'), ['title' => 'New title', 'body' => 'My typed text.', 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)], [], [], InPlace::fromModal($shown))
            ->assertRedirect('/admin/documents/'.A::id('page').'/edit');
        $form = $this->get('/admin/documents/'.A::id('page').'/edit', self::FROM_MODAL);

        $html = (string) $form->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-modal-body', $html);
        $form->assertSee(self::CHANGED)->assertSee('My typed text.')->assertSee('value="New title"', false);
        $form->assertSee('href="'.url('/admin/documents/'.A::id('page')).'" target="_blank" rel="noopener" data-testid="openCurrentVersion">Open the current version</a>', false);
        $form->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false)->assertDontSee(e(self::NEWER), false);
        $this->assertSame(self::TAG, $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions')[0]['headers']['If-Match'] ?? null);
    }

    public function test_after_a_save_over_a_change_made_since_saving_again_unchanged_is_refused_again_and_once_the_document_is_opened_again_it_saves(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url('/admin/documents/'.A::id('page'));
        $typed = ['title' => 'New title', 'body' => 'My typed text.', 'idempotencyKey' => str_repeat('k', 32)];
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->answer('POST', '/api/v1/documents/'.A::id('page').'/versions', 412, A::refusal('changedSinceRead', self::CHANGED));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::NEWER, 'version' => 4]));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::NEWER, 'version' => 4]));
        $this->api->answer('POST', '/api/v1/documents/'.A::id('page').'/versions', 412, A::refusal('changedSinceRead', self::CHANGED));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::NEWER, 'version' => 4]));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::NEWER, 'version' => 4]));
        $this->api->answer('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::document(['version' => 5]));

        $this->call('PATCH', '/admin/documents/'.A::id('page'), [...$typed, 'etag' => self::TAG], [], [], InPlace::fromModal($shown))->assertRedirect('/admin/documents/'.A::id('page').'/edit');
        $refused = (string) $this->get('/admin/documents/'.A::id('page').'/edit', self::FROM_MODAL)->assertSee(self::CHANGED)->getContent();
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $refused);
        $this->call('PATCH', '/admin/documents/'.A::id('page'), [...$typed, 'etag' => self::TAG], [], [], InPlace::fromModal($shown))->assertRedirect('/admin/documents/'.A::id('page').'/edit');
        $this->get('/admin/documents/'.A::id('page').'/edit', self::FROM_MODAL)->assertSee(self::CHANGED)->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $opened = $this->get('/admin/documents/'.A::id('page').'/edit', self::FROM_MODAL)->assertDontSee(self::CHANGED);
        $opened->assertSee('<input type="hidden" name="etag" value="'.e(self::NEWER).'">', false);
        $this->call('PATCH', '/admin/documents/'.A::id('page'), [...$typed, 'idempotencyKey' => str_repeat('m', 32), 'etag' => self::NEWER], [], [], InPlace::fromModal($shown))->assertNoContent();

        $this->assertSame([self::TAG, self::TAG, self::NEWER], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions')),
            'Pressed again, the save is sent from the version opened and refused; only once opened again is it sent from the newer one.');
    }

    public function test_previewing_an_edit_draws_the_documents_own_pictures_and_keeps_the_tag_it_was_drawn_with(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::NEWER]));

        $page = $this->patch('/admin/documents/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => '![map](file:'.A::id('mapFile').')', 'etag' => self::TAG, 'preview' => '1']);

        $page->assertOk()->assertSee('<img class="img-fluid rounded" src="'.url('/admin/documents/'.A::id('page').'/files/'.A::id('mapFile')).'" alt="map">', false);
        $page->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'));
    }

    public function test_a_new_text_saved_in_the_modal_closes_into_the_head_and_the_text_redrawn(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url('/admin/documents/'.A::id('page'));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::NEWER, 'version' => 4, 'title' => 'Sample shop rules, revised', 'body' => 'Read it twice.']));
        $this->api->answer('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::document(['version' => 4]));

        $this->call('PATCH', '/admin/documents/'.A::id('page'), ['title' => 'Sample shop rules, revised', 'body' => 'Read it twice.', 'etag' => self::TAG, 'idempotencyKey' => str_repeat('k', 32)], [], [], InPlace::fromModal($shown))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $shown);
        $html = (string) $this->get($shown, InPlace::read(ShowDocument::TEXT))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowDocument::TEXT);
        $this->assertStringContainsString('>Sample shop rules, revised</h1>', $parts['documentHead']);
        $this->assertStringContainsString('Version 4, saved', $parts['documentText']);
        $this->assertStringContainsString('Read it twice.', $parts['documentText']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The document was saved as version 4.</div>', $html);
        $tag = '<input type="hidden" name="etag" value="'.e(self::NEWER).'">';
        $this->assertStringContainsString($tag, $parts['documentHead'], 'Delete, redrawn, carries the new tag.');
        $this->assertStringContainsString($tag, $parts['documentMenu'], 'The menu\'s button, redrawn, carries the new tag.');
        $this->assertStringNotContainsString(e(self::TAG), $html, 'No form of the page keeps the old tag.');
    }

    public function test_change_offers_who_can_read_it_alone_the_holders_of_a_certification_among_the_choices(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['audience' => ['set' => 'certificationHolders', 'recordId' => A::id('lathe')]]));

        $form = $this->get('/admin/documents/'.A::id('page').'/audience');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Who can read it', 'Of Sample shop rules.', 'Everyone', 'Members in good standing', 'Members in good standing or in their grace period',
            'Members on one plan', 'People who hold one role', 'Holders of one certification', 'Certification', 'Sample lathe', 'Save']);
        $form->assertSee('name="audience" value="certificationHolders" checked', false)->assertSee('<option value="'.A::id('lathe').'" selected>Sample lathe</option>', false);
        $form->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $form->assertDontSee('name="title"', false)->assertDontSee('name="body"', false)->assertDontSee('name="inMenu"', false)->assertDontSee('name="idempotencyKey"', false);
    }

    public function test_a_refused_list_of_certifications_is_drawn_in_the_servers_words_in_place_of_its_choices(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([self::plan('basicPlan', 'Sample basic')]));
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([A::role('steward', 'Sample steward')]));
        $this->api->answer('GET', '/api/v1/certifications', 403, A::refusal('permissionMissing', 'You may not see the certifications.', [], 'access.certification.view'));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $html = (string) $this->get('/admin/documents/'.A::id('page').'/audience')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="audienceList-certificationHolders">.*You may not see the certifications\.#s', $html);
        $this->assertStringNotContainsString('id="documentAudience-certificationId"', $html, 'No list of certifications is drawn.');
        $this->assertStringContainsString('Sample basic', $html, 'The other lists are drawn as they are.');
    }

    public function test_change_sends_the_audience_alone_and_closes_into_the_card_redrawn(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url('/admin/documents/'.A::id('page'));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['audience' => ['set' => 'certificationHolders', 'recordId' => A::id('lathe')]]));
        $this->api->answer('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::document(['audience' => ['set' => 'certificationHolders', 'recordId' => A::id('lathe')]]));
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([self::certification('lathe', 'Sample lathe')]));

        $this->call('PATCH', '/admin/documents/'.A::id('page').'/audience', ['audience' => 'certificationHolders', 'certificationId' => A::id('lathe'), 'planId' => A::id('basicPlan'), 'etag' => self::TAG], [], [], InPlace::fromModal($shown))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $shown);
        $html = (string) $this->get($shown, InPlace::read(ShowDocument::AUDIENCE))->assertOk()->getContent();

        $this->assertSame([['audience' => ['set' => 'certificationHolders', 'recordId' => A::id('lathe')]]], array_column($this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')), 'body'));
        $this->assertSame(self::TAG, $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page'))[0]['headers']['If-Match'] ?? null);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'), 'Change writes no version.');
        $this->assertStringContainsString('Holders of the certification Sample lathe', InPlace::part($html, 'documentAudience'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Who can read it was changed.</div>', $html);
    }

    public function test_a_refused_audience_goes_back_to_its_form_in_the_apis_words_with_the_choice_put_back(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->answer('PATCH', '/api/v1/documents/'.A::id('page'), 422, A::refusal('unknownReference', 'That certification is not on record.'));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $this->assertBackWithRefusal($this->patch('/admin/documents/'.A::id('page').'/audience', ['audience' => 'certificationHolders', 'certificationId' => A::id('lathe'), 'etag' => self::TAG]),
            '/admin/documents/'.A::id('page').'/audience', 'That certification is not on record.');
    }

    public function test_a_change_of_who_can_read_it_over_a_change_made_since_is_drawn_in_place_with_the_choice_put_back_and_the_tag_sent(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->answer('PATCH', '/api/v1/documents/'.A::id('page'), 412, A::refusal('changedSinceRead', self::CHANGED));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['etag' => self::NEWER, 'audience' => ['set' => 'roleHolders', 'recordId' => A::id('steward')]]));

        $this->patch('/admin/documents/'.A::id('page').'/audience', ['audience' => 'everyone', 'etag' => self::TAG])
            ->assertRedirect('/admin/documents/'.A::id('page').'/audience');
        $form = $this->get('/admin/documents/'.A::id('page').'/audience', self::FROM_MODAL);

        $form->assertSeeInOrder([self::CHANGED, 'Who can read it', 'Everyone']);
        $form->assertSee('name="audience" value="everyone" checked', false)->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
    }

    public function test_a_change_the_server_answers_as_sent_without_its_tag_is_drawn_in_place_in_its_words_and_logged_as_a_fault_of_the_page(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->answer('PATCH', '/api/v1/documents/'.A::id('page'), 428, A::refusal('ifMatchNeeded', 'Open it first, then save.'));

        $this->patch('/admin/documents/'.A::id('page').'/audience', ['audience' => 'everyone', 'etag' => self::TAG])
            ->assertRedirect('/admin/documents/'.A::id('page').'/audience');

        $this->assertTrue($log->has('error', RefusalsForPeople::UNTAGGED));
        $this->get('/admin/documents/'.A::id('page').'/audience', self::FROM_MODAL)->assertSee('Open it first, then save.')->assertSee('name="audience" value="everyone" checked', false);
    }

    public function test_a_change_to_the_audience_the_document_already_has_sends_nothing_and_closes_as_done(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $this->patch('/admin/documents/'.A::id('page').'/audience', ['audience' => 'goodStanding', 'etag' => self::TAG])
            ->assertRedirect('/admin/documents/'.A::id('page'));

        $this->assertSame('Nothing was changed.', session('admin.done'));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')));
    }

    public function test_an_edit_sent_without_its_tag_sends_nothing_and_is_drawn_as_the_server_would_with_the_fault_logged(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $this->assertBackWithRefusal($this->patch('/admin/documents/'.A::id('page'), ['title' => 'New title', 'body' => 'Text.', 'idempotencyKey' => str_repeat('k', 32)]),
            '/admin/documents/'.A::id('page').'/edit', 'Open it first, then save.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'));
        $this->assertTrue($log->has('error', RefusalsForPeople::UNTAGGED));
    }

    public function test_remove_from_the_menu_and_add_to_the_menu_each_send_in_menu_alone_and_redraw_the_card_in_place(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url('/admin/documents/'.A::id('page'));
        $this->api->answer('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::document(['inMenu' => false, 'etag' => self::NEWER]));
        $this->api->answer('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['inMenu' => false, 'etag' => self::NEWER]));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $this->call('PATCH', '/admin/documents/'.A::id('page').'/menu', ['inMenu' => '0', 'etag' => self::TAG], [], [], InPlace::pressed(ShowDocument::MENU, $shown))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $shown);
        $removed = (string) $this->get($shown, InPlace::read(ShowDocument::MENU))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#name="etag" value="([^"]*)"#', InPlace::part($removed, 'documentMenu'), $redrawn), 'The redrawn button carries a tag.');
        $this->call('PATCH', '/admin/documents/'.A::id('page').'/menu', ['inMenu' => '1', 'etag' => html_entity_decode($redrawn[1] ?? '', ENT_QUOTES)], [], [], InPlace::pressed(ShowDocument::MENU, $shown))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $shown);
        $added = (string) $this->get($shown, InPlace::read(ShowDocument::MENU))->assertOk()->getContent();

        $this->assertSame([['inMenu' => false], ['inMenu' => true]], array_column($this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')), 'body'));
        $this->assertSame([self::TAG, self::NEWER], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page'))), 'The second press sends the tag the redrawn button carries.');
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::NEWER).'">', InPlace::part($removed, 'documentMenu'), 'The button, redrawn, carries the document\'s new tag.');
        $this->assertStringContainsString('Not in the menu.', InPlace::part($removed, 'documentMenu'));
        $this->assertStringContainsString('Add to the menu', InPlace::part($removed, 'documentMenu'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The document was removed from the menu.</div>', $removed);
        $this->assertStringContainsString('In the menu, on Documents.', InPlace::part($added, 'documentMenu'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The document was added to the menu.</div>', $added);
    }

    public function test_a_refused_change_of_the_menu_stands_in_its_card(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url('/admin/documents/'.A::id('page'));
        $this->api->answer('PATCH', '/api/v1/documents/'.A::id('page'), 403, A::refusal('permissionMissing', 'You may not manage documents.', [], 'messages.document.manage'));

        $this->call('PATCH', '/admin/documents/'.A::id('page').'/menu', ['inMenu' => '0', 'etag' => self::TAG], [], [], InPlace::pressed(ShowDocument::MENU, $shown))->assertRedirect($shown);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $html = (string) $this->get($shown, InPlace::read(ShowDocument::MENU))->assertOk()->getContent();

        $this->assertStringContainsString('You may not manage documents.', InPlace::part($html, 'documentMenu'));
    }

    public function test_deleting_a_document_retires_it_and_goes_back_to_the_list(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('DELETE', '/api/v1/documents/'.A::id('page'), 200, self::document(['retiredAt' => A::MOMENT, 'files' => []]));

        $this->delete('/admin/documents/'.A::id('page'), ['etag' => self::TAG])->assertRedirect('/admin/documents');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/documents/'.A::id('page')));
        $this->assertSame(self::TAG, $this->api->callsTo('DELETE', '/api/v1/documents/'.A::id('page'))[0]['headers']['If-Match'] ?? null);
        $this->assertSame('The document was deleted.', session('admin.done'));
    }

    public function test_a_refused_delete_is_shown_on_the_page(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('DELETE', '/api/v1/documents/'.A::id('page'), 403, A::refusal('permissionMissing', 'You may not manage documents.', [], 'messages.document.manage'));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $this->from('/admin/documents/'.A::id('page'))->delete('/admin/documents/'.A::id('page'), ['etag' => self::TAG])->assertRedirect('/admin/documents/'.A::id('page'));
        $this->get('/admin/documents/'.A::id('page'))->assertSee('You may not manage documents.');
    }

    public function test_the_file_form_lists_the_files_a_name_replaces(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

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
        $this->api->answer('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/Shop-rules-final.pdf', 200, self::file('newFile', 'Shop-rules-final.pdf', 'pdf'));
        $this->api->answer('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/rules.pdf', 200, self::file('rulesFile', 'rules.pdf', 'pdf'));

        $this->post('/admin/documents/'.A::id('page').'/files', ['name' => '', 'etag' => self::TAG, 'file' => UploadedFile::fake()->createWithContent('Shop rules (final).pdf', $pdf)])
            ->assertRedirect('/admin/documents/'.A::id('page'));
        $this->assertSame('Shop-rules-final.pdf was added to the document.', session('admin.done'));
        $this->post('/admin/documents/'.A::id('page').'/files', ['name' => 'rules.pdf', 'etag' => self::TAG, 'file' => UploadedFile::fake()->createWithContent('other.pdf', $pdf)]);

        $this->assertSame($pdf, $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/Shop-rules-final.pdf')[0]['body']);
        $replaced = $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/rules.pdf')[0];
        $this->assertSame([$pdf, self::TAG], [$replaced['body'], $replaced['headers']['If-Match'] ?? null], 'A file put at a name the document has goes with the tag the form was drawn with.');
    }

    public function test_a_file_form_with_no_file_or_a_bad_name_is_not_sent(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $this->assertBackWithRefusal($this->post('/admin/documents/'.A::id('page').'/files', ['name' => 'rules.pdf']), '/admin/documents/'.A::id('page').'/files/new', 'Choose a file to add.', 'pageFile-file');
        $this->post('/admin/documents/'.A::id('page').'/files', ['name' => '../rules', 'file' => UploadedFile::fake()->createWithContent('rules.pdf', 'bytes')])
            ->assertRedirect('/admin/documents/'.A::id('page').'/files/new');
        $this->get('/admin/documents/'.A::id('page').'/files/new')->assertSee('Give the file a name of letters')->assertSee('value="../rules"', false);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/rules'));
    }

    public function test_a_refused_file_goes_back_to_its_form_in_the_apis_words(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->answer('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/page.html', 422, A::refusal('fileRefused', 'A document takes pictures, PDF documents, plain text and CSV files.'));

        $this->assertBackWithRefusal($this->post('/admin/documents/'.A::id('page').'/files', ['name' => '', 'etag' => self::TAG, 'file' => UploadedFile::fake()->createWithContent('page.html', '<html></html>')]),
            '/admin/documents/'.A::id('page').'/files/new', 'A document takes pictures, PDF documents, plain text and CSV files.');
    }

    public function test_remove_in_place_redraws_the_files_and_the_text_and_a_refusal_stands_in_the_files_card(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url('/admin/documents/'.A::id('page'));
        $this->api->answer('DELETE', '/api/v1/documents/'.A::id('page').'/files/'.A::id('rulesFile'), 204, null);
        $this->api->answer('DELETE', '/api/v1/documents/'.A::id('page').'/files/'.A::id('mapFile'), 403, A::refusal('permissionMissing', 'You may not manage documents.', [], 'messages.document.manage'));

        $this->call('DELETE', '/admin/documents/'.A::id('page').'/files/'.A::id('rulesFile'), [], [], [], InPlace::pressed(ShowDocument::FILES, $shown))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $shown);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['version' => 4, 'files' => [self::file('mapFile', 'map.png', 'png')]]));
        $removed = (string) $this->get($shown, InPlace::read(ShowDocument::FILES))->assertOk()->getContent();
        $this->call('DELETE', '/admin/documents/'.A::id('page').'/files/'.A::id('mapFile'), [], [], [], InPlace::pressed(ShowDocument::FILES, $shown))->assertRedirect($shown);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['files' => [self::file('mapFile', 'map.png', 'png')]]));
        $refused = (string) $this->get($shown, InPlace::read(ShowDocument::FILES))->assertOk()->getContent();

        $files = InPlace::part($removed, 'documentFiles');
        $this->assertStringNotContainsString('rules.pdf', $files);
        $this->assertSame(1, substr_count($files, 'data-testid="removeFile"'));
        $this->assertStringContainsString('Version 4, saved', InPlace::part($removed, 'documentText'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The file was removed. Its bytes are not kept.</div>', $removed);
        $this->assertMatchesRegularExpression('#You may not manage documents\..*data-testid="pageFile"#s', InPlace::part($refused, 'documentFiles'), 'The refusal stands in the files\' card, above the rows.');
        $this->assertStringNotContainsString('data-mh-notice', InPlace::part($refused, 'documentFiles'));
    }

    public function test_a_file_added_in_the_modal_closes_into_the_files_redrawn(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url('/admin/documents/'.A::id('page'));
        $this->api->answer('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/plan.pdf', 200, self::file('planFile', 'plan.pdf', 'pdf'));

        $this->call('POST', '/admin/documents/'.A::id('page').'/files', ['name' => '', 'etag' => self::TAG], [], ['file' => UploadedFile::fake()->createWithContent('plan.pdf', "%PDF-1.7\nsample")], InPlace::fromModal($shown))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $shown);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document(['files' => [self::file('planFile', 'plan.pdf', 'pdf')]]));
        $html = (string) $this->get($shown, InPlace::read(ShowDocument::FILES))->assertOk()->getContent();

        $this->assertStringContainsString('plan.pdf', InPlace::part($html, 'documentFiles'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">plan.pdf was added to the document.</div>', $html);
    }

    public function test_delete_is_a_page_of_its_own(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());

        $html = (string) $this->get('/admin/documents/'.A::id('page'))->assertOk()->getContent();

        $this->assertStringContainsString('action="'.url('/admin/documents/'.A::id('page')).'" data-mh-page >', $html);
    }

    public function test_a_file_is_given_as_an_attachment_and_never_as_a_page(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answerFile('GET', '/api/v1/documents/'.A::id('page').'/files/'.A::id('rulesFile'), '<html><script>alert(1)</script></html>', 'text/html', 'rules.html');
        $this->api->answerFile('GET', '/api/v1/documents/'.A::id('page').'/files/'.A::id('mapFile'), "\x89PNG\r\n\x1a\nmap", 'image/png', 'map.png');

        $file = $this->get('/admin/documents/'.A::id('page').'/files/'.A::id('rulesFile'));
        $picture = $this->get('/admin/documents/'.A::id('page').'/files/'.A::id('mapFile'));

        $file->assertOk()->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('Content-Disposition', 'attachment; filename="rules.html"');
        $this->assertStringContainsString('no-store', (string) $file->headers->get('Cache-Control'));
        $picture->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_the_versions_are_listed_first_first_each_a_link_with_who_made_it(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::document());
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page').'/versions', 200, A::list([
            self::version(1, ['files' => [['id' => A::id('rulesFile'), 'name' => 'rules.pdf', 'type' => 'pdf', 'sizeBytes' => 900, 'bytesKept' => false]]]),
            self::version(2, ['madeByPersonId' => null, 'madeByIntegrationKeyId' => A::id('key')]),
        ], 'moreVersions'));

        $page = $this->get('/admin/documents/'.A::id('page').'/versions');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Versions of Sample shop rules', 'Sample shop rules', 'Add file', 'Overview', 'Versions', 'The document stands at version 3.', 'Version', 'Title', 'Files', 'Made by', 'Saved']);
        $page->assertSee('href="'.url('/admin/documents/'.A::id('page')).'" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab', false)->assertSee('id="tabPanel" data-mh-part', false);
        $page->assertSeeInOrder(['Version 1', 'Sample shop rules', '1', 'Who made it', 'Version 2', '0', 'An integration key']);
        $page->assertDontSee('Who could see it');
        $page->assertSee('href="'.url('/admin/documents/'.A::id('page').'/versions/1').'"', false);
        $page->assertSee('href="'.url('/admin/people/'.A::id('writer')).'"', false);
        $page->assertSee('href="'.url('/admin/documents/'.A::id('page').'/versions?cursor=moreVersions').'"', false);
    }

    public function test_a_version_is_read_only_and_says_which_bytes_are_not_kept(): void
    {
        $this->signInHolding(self::MANAGER);
        $body = '![old map](file:'.A::id('mapFile').') and [rules](file:'.A::id('rulesFile').")\n";
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page').'/versions/2', 200, self::version(2, ['body' => $body, 'files' => [
            ['id' => A::id('rulesFile'), 'name' => 'rules.pdf', 'type' => 'pdf', 'sizeBytes' => 900, 'bytesKept' => true],
            ['id' => A::id('mapFile'), 'name' => 'map.png', 'type' => 'png', 'sizeBytes' => 2500000, 'bytesKept' => false],
        ]]));

        $page = $this->get('/admin/documents/'.A::id('page').'/versions/2');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['Sample shop rules, version 2', 'Saved', 'the person who made it']);
        $page->assertDontSee('Shown to');
        $this->assertStringContainsString('![old map](file:'.A::id('mapFile').')', $html, 'A picture whose bytes are not kept shows as typed.');
        $this->assertStringContainsString('<a href="'.url('/admin/documents/'.A::id('page').'/files/'.A::id('rulesFile')).'" download>rules</a>', $html);
        $page->assertSeeInOrder(['rules.pdf', 'PDF document', '900 bytes', 'map.png', 'Not kept: it was replaced or removed since.', 'PNG picture', '2.5 MB']);
        $page->assertSee('href="'.url('/admin/documents/'.A::id('page').'/versions/1').'"', false);
        foreach (['<form', 'data-mh-modal '] as $offer) {
            $this->assertStringNotContainsString($offer.' class="mh-modal__form"', $html, 'A version offers nothing to change.');
        }
    }
}
