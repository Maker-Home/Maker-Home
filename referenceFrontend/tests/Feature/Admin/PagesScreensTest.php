<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Pages\ShowPage;
use App\Http\Middleware\AnswerModal;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin's screens for pages (docs/design.md CNT-1 to CNT-4, SEC-19), with the client faked: the
 * Pages screen with each page's audience, version and status, and the menu entry; the form that creates
 * a page, with its idempotency key, its audience and Preview; a page as it stands, its text drawn from
 * the server's marks with nothing typed becoming markup, and its files; the form that changes it, which
 * sends only what differs with the version it was drawn from; Delete; a file added, saved and removed;
 * and its versions, each read only.
 */
final class PagesScreensTest extends AdminScreenTestCase
{
    /** The permissions of a person who looks after pages. */
    private const array MANAGER = ['messages.document.viewAll', 'messages.document.manage'];

    /** The header the modal's script sends with a form. */
    private const array FROM_MODAL = [AnswerModal::HEADER => '1'];

    /**
     * A page as the API gives it.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function page(array $fields = []): array
    {
        return ['id' => A::id('page'), 'title' => 'Sample shop rules', 'body' => "# Before you start\nRead *all* of it.\n",
            'audience' => ['set' => 'goodStanding', 'recordId' => null], 'inMenu' => true, 'version' => 3, 'changedAt' => A::MOMENT, 'retiredAt' => null,
            'yours' => ['mayChange' => true], 'audienceInUse' => true,
            'files' => [self::file('rulesFile', 'rules.pdf', 'pdf'), self::file('mapFile', 'map.png', 'png')], ...$fields];
    }

    /**
     * A file of a page as the API gives it.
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
     * A row of the list of every page.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $title  Its title.
     * @param  ?array<string, mixed>  $audience  Its audience; null for everyone.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function heading(string $word, string $title, ?array $audience, array $fields = []): array
    {
        return ['id' => A::id($word), 'title' => $title, 'audience' => $audience, 'audienceInUse' => true, 'inMenu' => true, 'version' => 1, 'changedAt' => A::MOMENT, 'retiredAt' => null,
            'yours' => ['mayChange' => true], ...$fields];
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
        return ['id' => A::id($word), 'name' => $name, 'price' => ['amount' => 2500, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 1,
            'gracePeriodSeconds' => 1209600, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT];
    }

    /**
     * A version of the page as the API gives it.
     *
     * @param  int  $number  Its number.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function version(int $number, array $fields = []): array
    {
        return ['documentId' => A::id('page'), 'number' => $number, 'title' => 'Sample shop rules', 'body' => "Read it.\n",
            'files' => [], 'madeByPersonId' => A::id('writer'), 'createdAt' => A::MOMENT, ...$fields];
    }

    /**
     * The methods of the calls that write a page, in the order they were made.
     *
     * @return list<string>
     */
    private function writes(): array
    {
        $paths = ['/api/v1/documents/'.A::id('page'), '/api/v1/documents/'.A::id('page').'/versions'];

        return array_values(array_map(static fn (array $call): string => $call['method'], array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET' && in_array($call['path'], $paths, true))));
    }

    /** Answer the two lists the page form chooses from. */
    private function answerChoices(): void
    {
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([self::plan('basicPlan', 'Sample basic')]));
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([A::role('steward', 'Sample steward')]));
    }

    public function test_the_list_names_each_pages_audience_version_and_status_and_offers_create_page(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([
            self::heading('rules', 'Sample shop rules', ['set' => 'onPlan', 'recordId' => A::id('basicPlan')]),
            self::heading('stewards', 'Sample steward notes', ['set' => 'roleHolders', 'recordId' => A::id('goneRole')], ['audienceInUse' => false]),
            self::heading('old', 'Sample old page', null, ['retiredAt' => A::MOMENT]),
        ], 'nextPages'));
        $this->api->answer('GET', '/api/v1/plans', 200, A::list([self::plan('basicPlan', 'Sample basic')]));
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([]));

        $page = $this->get('/admin/pages');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Pages');
        $page->assertSeeInOrder(['Title', 'Who can see it', 'Version', 'Last updated', 'Status']);
        $page->assertSeeInOrder(['Sample shop rules', 'Members on the plan Sample basic', 'Version 1', 'Shown']);
        $page->assertSeeInOrder(['Sample steward notes', 'People who hold a role', 'Shown to nobody', 'The plan or role it is for is gone.']);
        $page->assertSeeInOrder(['Sample old page', 'Everyone', 'Deleted']);
        $page->assertSee('href="'.url('/admin/pages/'.A::id('rules')).'"', false);
        $page->assertSee('href="'.url('/admin/pages/new').'" data-mh-modal data-mh-page data-testid="createPage"', false);
        $page->assertSee('href="'.url('/admin/pages?cursor=nextPages').'"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/documents'));
    }

    public function test_the_list_asks_no_plan_or_role_where_no_page_names_one(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([self::heading('rules', 'Sample shop rules', ['set' => 'goodStanding', 'recordId' => null])]));

        $this->get('/admin/pages')->assertOk()->assertSee('Members in good standing');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/roles'));
    }

    public function test_a_person_who_may_only_see_pages_is_shown_each_change_disabled(): void
    {
        $this->signInHolding(['messages.document.viewAll']);
        $this->api->answer('GET', '/api/v1/documents', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());

        $list = $this->get('/admin/pages');
        $page = $this->get('/admin/pages/'.A::id('page'));

        self::assertMenuOffers($list, 'Pages');
        $list->assertSee('No page yet.');
        self::assertControlDisabled($list, 'createPage');
        self::assertControlDisabled($list, 'createFirstPage');
        foreach (['editPage', 'addFile', 'retirePage', 'removeFile'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        $page->assertSee('href="'.url('/admin/pages/'.A::id('page').'/versions').'" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab', false);
        $this->assertControlsDisabledNotLeftOut('/admin/pages', [PermissionKey::MessagesDocumentViewAll], function (): void {
            $this->api->answer('GET', '/api/v1/documents', 200, A::list([]));
        });
        $this->assertControlsDisabledNotLeftOut('/admin/pages/'.A::id('page'), [PermissionKey::MessagesDocumentViewAll], function (): void {
            $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());
        });
    }

    public function test_a_person_who_may_not_see_pages_is_not_offered_them_and_is_refused_in_the_right_words(): void
    {
        $this->signInHolding(['members.person.list']);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([self::heading('rules', 'Sample shop rules', null)]));
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());

        foreach (['/admin/pages', '/admin/pages/'.A::id('page'), '/admin/pages/'.A::id('page').'/edit', '/admin/pages/'.A::id('page').'/versions'] as $path) {
            $page = $this->get($path);

            self::assertAdminPage($page, 403);
            $page->assertSee('data-code="permissionMissing"', false)->assertSee('You do not have permission to do that.')->assertDontSee('Sample shop rules');
        }
        self::assertMenuDisables($page, 'Pages');
        $this->assertSame([], [...$this->api->callsTo('GET', '/api/v1/documents'), ...$this->api->callsTo('GET', '/api/v1/documents/'.A::id('page'))], 'No screen asks for what it would not draw.');
    }

    public function test_an_admin_whose_roles_powers_have_lapsed_is_led_to_the_second_factor_and_never_shown_a_members_list(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->fallback('GET', '/api/v1/tokens/current', 200, ['rolePowersLive' => false] + A::currentToken($this->personId, $this->sessionId, self::MANAGER));
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([self::heading('rules', 'Sample shop rules', null)]));
        $this->api->fallback('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());

        foreach (['/admin/pages', '/admin/pages/'.A::id('page')] as $path) {
            $refused = $this->get($path);

            self::assertAdminPage($refused, 403);
            $refused->assertSee('data-code="secondFactorNeeded"', false)->assertSee('data-testid="secondFactorAgain"', false)->assertSee('data-testid="confirmDialog"', false)->assertDontSee('Sample shop rules');
        }
        $this->assertSame([], [...$this->api->callsTo('GET', '/api/v1/documents'), ...$this->api->callsTo('GET', '/api/v1/documents/'.A::id('page'))]);
    }

    public function test_the_create_form_asks_the_title_the_body_with_its_marks_and_who_can_see_it_with_a_key(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();

        $form = $this->get('/admin/pages/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Create page', 'Title', 'Body', 'Marks the body may use', '# Heading', '- Item', '*text*', 'Who can see it',
            'Everyone', 'Members in good standing', 'Members on one plan', 'People who hold one role', 'Plan', 'Sample basic', 'Role', 'Sample steward', 'Preview', 'Create page']);
        $form->assertSee('name="audience" value="goodStanding" checked', false);
        $form->assertSee('data-mh-shown-when="audience:onPlan"', false)->assertSee('data-mh-shown-when="audience:roleHolders"', false);
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', (string) $form->getContent());
        $form->assertDontSee('name="fromVersion"', false)->assertDontSee('data-testid="pagePreview"', false);
    }

    public function test_creating_a_page_sends_its_fields_with_the_key_and_goes_to_its_page(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('POST', '/api/v1/documents', 201, self::page(['version' => 1, 'files' => []]));

        $sent = $this->post('/admin/pages', ['title' => 'Sample shop rules', 'body' => "# Before you start\r\nRead it.", 'audience' => 'onPlan',
            'planId' => A::id('basicPlan'), 'roleId' => A::id('steward'), 'idempotencyKey' => str_repeat('k', 32)]);

        $sent->assertRedirect('/admin/pages/'.A::id('page'));
        $call = $this->api->callsTo('POST', '/api/v1/documents')[0];
        $this->assertSame(['title' => 'Sample shop rules', 'body' => "# Before you start\nRead it.", 'audience' => ['set' => 'onPlan', 'recordId' => A::id('basicPlan')]], $call['body']);
        $this->assertSame(str_repeat('k', 32), $call['headers']['Idempotency-Key']);
        $this->assertSame('The page was created. Add its files here.', session('admin.done'));
    }

    public function test_a_page_for_everyone_is_sent_with_no_audience(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('POST', '/api/v1/documents', 201, self::page(['audience' => null, 'files' => []]));

        $this->post('/admin/pages', ['title' => 'Open hours', 'body' => '', 'audience' => 'everyone', 'idempotencyKey' => str_repeat('k', 32)]);

        $this->assertSame(['title' => 'Open hours', 'body' => '', 'audience' => null], $this->api->callsTo('POST', '/api/v1/documents')[0]['body']);
    }

    public function test_a_plan_chosen_with_no_plan_named_is_not_sent(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();

        $this->assertBackWithRefusal($this->post('/admin/pages', ['title' => 'Rules', 'body' => 'Text.', 'audience' => 'onPlan', 'planId' => '', 'idempotencyKey' => str_repeat('k', 32)]),
            '/admin/pages/new', 'Choose the plan whose members can see the page.', 'page-planId');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents'));
    }

    public function test_a_refused_page_goes_back_to_its_form_in_the_apis_words_with_what_was_typed(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->answer('POST', '/api/v1/documents', 400, A::refusal('malformed', 'A title holds no control character.', ['title' => 'Remove the control character.']));

        $this->assertBackWithRefusal($this->post('/admin/pages', ['title' => 'Rules', 'body' => 'Kept text.', 'audience' => 'goodStandingOrGrace', 'idempotencyKey' => str_repeat('k', 32)]),
            '/admin/pages/new', 'A title holds no control character.', 'page-title');
        $this->post('/admin/pages', ['title' => 'Rules', 'body' => 'Kept text.', 'audience' => 'goodStandingOrGrace', 'idempotencyKey' => str_repeat('k', 32)]);
        $this->get('/admin/pages/new')->assertSee('Kept text.')->assertSee('name="audience" value="goodStandingOrGrace" checked', false);
    }

    public function test_preview_draws_the_text_as_members_will_see_it_and_creates_nothing(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();

        $page = $this->post('/admin/pages', ['title' => 'Rules', 'body' => "## Tools\n- Wear [glasses](https://example.org/glasses)\n<script>alert('typed')</script> [no](javascript:alert(1))",
            'audience' => 'goodStanding', 'idempotencyKey' => str_repeat('k', 32), 'preview' => '1'], self::FROM_MODAL);

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('data-mh-modal-body', $html, 'The modal shows the preview in place of the form.');
        $this->assertStringContainsString('data-testid="pagePreview"', $html);
        $this->assertStringContainsString('<h4 class="mt-3">Tools', $html);
        $this->assertStringContainsString('<a href="https://example.org/glasses" rel="noopener noreferrer">glasses</a>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&#039;typed&#039;)&lt;/script&gt;', $html, 'A script typed into the text shows as text.');
        $this->assertStringNotContainsString("<script>alert('typed')", $html);
        $this->assertStringContainsString('[no](javascript:alert(1))', $html);
        $this->assertStringContainsString('name="idempotencyKey" value="'.str_repeat('k', 32).'"', $html, 'The form keeps its key, so a later save creates one page.');
        $this->assertStringContainsString('value="Rules"', $html);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents'));
    }

    public function test_a_page_draws_its_text_and_its_files_as_it_stands_from_one_read(): void
    {
        $this->signInHolding(self::MANAGER);
        $body = "# Before you start\n<b>bold</b> *all*\nThe [rules](file:".A::id('rulesFile').') and ![the map](file:'.A::id('mapFile').') and [gone](file:'.A::id('goneFile').")\n";
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page(['body' => $body]));

        $page = $this->get('/admin/pages/'.A::id('page'));

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('<h3 class="mt-3">Before you start', $html);
        $this->assertStringContainsString('&lt;b&gt;bold&lt;/b&gt; <em>all</em>', $html, 'Markup typed shows as text.');
        $file = url('/admin/pages/'.A::id('page').'/files/');
        $this->assertStringContainsString('<a href="'.$file.'/'.A::id('rulesFile').'" download>rules</a>', $html);
        $this->assertStringContainsString('<img class="img-fluid rounded" src="'.$file.'/'.A::id('mapFile').'" alt="the map">', $html);
        $this->assertStringContainsString('[gone](file:'.A::id('goneFile').')', $html, 'A file that is not the page\'s shows as typed.');
        $page->assertSeeInOrder(['Members in good standing', 'Version 3', 'rules.pdf', 'PDF document', '1.5 KB', '[rules.pdf](file:'.A::id('rulesFile').')', 'map.png', 'PNG picture', '![map.png](file:'.A::id('mapFile').')']);
        $page->assertSee('href="'.url('/admin/pages/'.A::id('page').'/edit').'" data-mh-modal data-mh-target="'.ShowPage::PAGE.'" data-testid="editPage"', false);
        $page->assertSee('href="'.url('/admin/pages/'.A::id('page').'/files/new').'" data-mh-modal data-mh-target="'.ShowPage::FILES.'" data-testid="addFile"', false);
        $page->assertSee('data-testid="retirePage"', false);
        $this->assertSame(2, substr_count($html, 'data-testid="removeFile"'));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/documents/'.A::id('page')));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans'), 'An audience that names no plan reads none.');
    }

    public function test_a_deleted_page_says_so_and_offers_nothing_to_change(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page(['retiredAt' => A::MOMENT, 'files' => []]));

        $page = $this->get('/admin/pages/'.A::id('page'));

        $page->assertSee('data-testid="retired"', false)->assertSee('A deleted page holds no files.');
        foreach (['editPage', 'addFile', 'retirePage'] as $testid) {
            $page->assertDontSee('data-testid="'.$testid.'"', false);
        }
    }

    public function test_the_edit_form_starts_from_the_page_with_its_version_and_its_files_marks(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page(['audience' => ['set' => 'roleHolders', 'recordId' => A::id('goneRole')]]));

        $form = $this->get('/admin/pages/'.A::id('page').'/edit');

        self::assertAdminPage($form);
        $form->assertSee('Edit Sample shop rules')->assertSee('value="Sample shop rules"', false)->assertSee('Read *all* of it.');
        $form->assertSee('name="fromVersion" value="3"', false)->assertSee('Saving keeps the page as version 4.');
        $form->assertSee('name="audience" value="roleHolders" checked', false);
        $form->assertSee('<option value="'.A::id('goneRole').'" selected>The role it is for now</option>', false);
        $form->assertSee('[rules.pdf](file:'.A::id('rulesFile').')')->assertSee('![map.png](file:'.A::id('mapFile').')');
        $form->assertSee('name="idempotencyKey"', false);
    }

    public function test_a_new_text_is_published_whole_as_a_version_with_the_version_it_was_drawn_from_and_the_key(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page(['audience' => ['set' => 'roleHolders', 'recordId' => A::id('goneRole')]]));
        $this->api->answer('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::page(['version' => 4]));

        $sent = $this->patch('/admin/pages/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => "# Before you start\r\nRead *all* of it, twice.", 'audience' => 'roleHolders',
            'roleId' => A::id('goneRole'), 'fromVersion' => '3', 'idempotencyKey' => str_repeat('k', 32)]);

        $sent->assertRedirect('/admin/pages/'.A::id('page'));
        $call = $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions')[0];
        $this->assertSame(['title' => 'Sample shop rules', 'body' => "# Before you start\nRead *all* of it, twice.", 'fromVersion' => 3], $call['body']);
        $this->assertSame(str_repeat('k', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')), 'The audience left as it was is not sent, so a role since retired is not refused.');
        $this->assertSame('The page was saved as version 4.', session('admin.done'));
    }

    public function test_a_new_audience_alone_is_changed_with_no_version_and_nothing_changed_sends_nothing(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());
        $this->api->answer('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::page(['audience' => null]));

        $this->patch('/admin/pages/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => "# Before you start\nRead *all* of it.\n", 'audience' => 'goodStanding', 'fromVersion' => '3'])
            ->assertRedirect('/admin/pages/'.A::id('page'));
        $this->assertSame('Nothing was changed.', session('admin.done'));
        $this->assertCount(0, $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')));

        $this->patch('/admin/pages/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => "# Before you start\nRead *all* of it.", 'audience' => 'everyone', 'fromVersion' => '3']);
        $this->assertSame(['audience' => null], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page'))[0]['body']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'));
        $this->assertSame('The page was saved.', session('admin.done'));
    }

    public function test_a_version_published_and_its_audience_then_refused_says_both(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());
        $this->api->answer('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::page(['version' => 4]));
        $this->api->answer('PATCH', '/api/v1/documents/'.A::id('page'), 422, A::refusal('unknownReference', 'That audience names nothing on record.'));

        $sent = $this->patch('/admin/pages/'.A::id('page'), ['title' => 'New title', 'body' => 'Text.', 'audience' => 'everyone', 'fromVersion' => '3', 'idempotencyKey' => str_repeat('k', 32)]);

        $sent->assertRedirect('/admin/pages/'.A::id('page'));
        $this->assertSame('The page was saved as version 4. Who can read it was not changed.', session('admin.done'));
        $this->assertNotNull(session('admin.refusal'));
    }

    public function test_a_narrower_audience_refused_with_a_new_text_publishes_nothing_and_goes_back_to_the_form(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page(['audience' => null]));
        $this->api->answer('PATCH', '/api/v1/documents/'.A::id('page'), 422, A::refusal('unknownReference', 'That audience names nothing on record.'));

        $this->assertBackWithRefusal($this->patch('/admin/pages/'.A::id('page'), ['title' => 'Stewards only', 'body' => 'Text.', 'audience' => 'goodStanding', 'fromVersion' => '3', 'idempotencyKey' => str_repeat('k', 32)]),
            '/admin/pages/'.A::id('page').'/edit', 'The page was not saved. That audience names nothing on record.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'), 'The new text is not published to the wider audience.');
    }

    public function test_a_narrower_audience_is_set_before_the_new_text(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page(['audience' => null]));
        $this->api->answer('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::page(['version' => 4]));
        $this->api->answer('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::page(['version' => 4]));

        $this->patch('/admin/pages/'.A::id('page'), ['title' => 'Members only', 'body' => 'Text.', 'audience' => 'goodStanding', 'fromVersion' => '3', 'idempotencyKey' => str_repeat('k', 32)])
            ->assertRedirect('/admin/pages/'.A::id('page'));
        $this->assertSame(['PATCH', 'POST'], $this->writes(), 'Narrowing: who can read it first, then the text.');
        $this->assertSame('The page was saved as version 4.', session('admin.done'));
    }

    public function test_a_wider_audience_is_set_after_the_new_text(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());
        $this->api->answer('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::page(['version' => 4]));
        $this->api->answer('PATCH', '/api/v1/documents/'.A::id('page'), 200, self::page(['version' => 4, 'audience' => null]));

        $this->patch('/admin/pages/'.A::id('page'), ['title' => 'For everyone', 'body' => 'Text.', 'audience' => 'everyone', 'fromVersion' => '3', 'idempotencyKey' => str_repeat('j', 32)])
            ->assertRedirect('/admin/pages/'.A::id('page'));
        $this->assertSame(['POST', 'PATCH'], $this->writes(), 'Widening: the text first, then who can read it.');
    }

    public function test_a_change_saved_meanwhile_by_someone_else_goes_back_to_the_form_in_the_apis_words(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());
        $this->api->answer('POST', '/api/v1/documents/'.A::id('page').'/versions', 409, A::refusal('documentChangedSince', 'Someone saved this page since you opened it. Open it again to see their change.'));

        $this->assertBackWithRefusal($this->patch('/admin/pages/'.A::id('page'), ['title' => 'New title', 'body' => 'Text.', 'audience' => 'goodStanding', 'fromVersion' => '2', 'idempotencyKey' => str_repeat('k', 32)]),
            '/admin/pages/'.A::id('page').'/edit', 'Someone saved this page since you opened it. Open it again to see their change.');
    }

    public function test_previewing_a_change_draws_the_pages_own_pictures_and_keeps_the_version(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->answerChoices();
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());

        $page = $this->patch('/admin/pages/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => '![map](file:'.A::id('mapFile').')', 'audience' => 'goodStanding', 'fromVersion' => '2', 'preview' => '1']);

        $page->assertOk()->assertSee('<img class="img-fluid rounded" src="'.url('/admin/pages/'.A::id('page').'/files/'.A::id('mapFile')).'" alt="map">', false);
        $page->assertSee('name="fromVersion" value="2"', false);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/documents/'.A::id('page')));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/documents/'.A::id('page').'/versions'));
    }

    public function test_deleting_a_page_retires_it_and_goes_back_to_the_list(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('DELETE', '/api/v1/documents/'.A::id('page'), 200, self::page(['retiredAt' => A::MOMENT, 'files' => []]));

        $this->delete('/admin/pages/'.A::id('page'))->assertRedirect('/admin/pages');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/documents/'.A::id('page')));
        $this->assertSame('Sample shop rules was deleted. Nobody is shown it now, and its versions are kept.', session('admin.done'));
    }

    public function test_a_refused_delete_is_shown_on_the_page(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('DELETE', '/api/v1/documents/'.A::id('page'), 403, A::refusal('permissionMissing', 'You may not manage pages.', [], 'messages.document.manage'));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());

        $this->from('/admin/pages/'.A::id('page'))->delete('/admin/pages/'.A::id('page'))->assertRedirect('/admin/pages/'.A::id('page'));
        $this->get('/admin/pages/'.A::id('page'))->assertSee('You may not manage pages.');
    }

    public function test_the_file_form_lists_the_files_a_name_replaces(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());

        $form = $this->get('/admin/pages/'.A::id('page').'/files/new');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Add a file', 'To Sample shop rules', 'File', 'Name', 'Files the page has now', 'rules.pdf', 'map.png', 'Add file']);
        $form->assertSee('enctype="multipart/form-data"', false);
    }

    public function test_adding_a_file_puts_its_bytes_at_its_own_name_or_the_one_given(): void
    {
        $this->signInHolding(self::MANAGER);
        $pdf = "%PDF-1.7\nsample";
        $this->api->answer('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/Shop-rules-final.pdf', 200, self::file('newFile', 'Shop-rules-final.pdf', 'pdf'));
        $this->api->answer('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/rules.pdf', 200, self::file('rulesFile', 'rules.pdf', 'pdf'));

        $this->post('/admin/pages/'.A::id('page').'/files', ['name' => '', 'file' => UploadedFile::fake()->createWithContent('Shop rules (final).pdf', $pdf)])
            ->assertRedirect('/admin/pages/'.A::id('page'));
        $this->assertSame('Shop-rules-final.pdf was added to the page.', session('admin.done'));
        $this->post('/admin/pages/'.A::id('page').'/files', ['name' => 'rules.pdf', 'file' => UploadedFile::fake()->createWithContent('other.pdf', $pdf)]);

        $this->assertSame($pdf, $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/Shop-rules-final.pdf')[0]['body']);
        $this->assertSame($pdf, $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/rules.pdf')[0]['body']);
    }

    public function test_a_file_form_with_no_file_or_a_bad_name_is_not_sent(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());

        $this->assertBackWithRefusal($this->post('/admin/pages/'.A::id('page').'/files', ['name' => 'rules.pdf']), '/admin/pages/'.A::id('page').'/files/new', 'Choose a file to add.', 'pageFile-file');
        $this->post('/admin/pages/'.A::id('page').'/files', ['name' => '../rules', 'file' => UploadedFile::fake()->createWithContent('rules.pdf', 'bytes')])
            ->assertRedirect('/admin/pages/'.A::id('page').'/files/new');
        $this->get('/admin/pages/'.A::id('page').'/files/new')->assertSee('Give the file a name of letters')->assertSee('value="../rules"', false);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/rules'));
    }

    public function test_a_refused_file_goes_back_to_its_form_in_the_apis_words(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());
        $this->api->answer('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/page.html', 422, A::refusal('fileRefused', 'A page takes pictures, PDF documents, plain text and CSV files.'));

        $this->assertBackWithRefusal($this->post('/admin/pages/'.A::id('page').'/files', ['name' => '', 'file' => UploadedFile::fake()->createWithContent('page.html', '<html></html>')]),
            '/admin/pages/'.A::id('page').'/files/new', 'A page takes pictures, PDF documents, plain text and CSV files.');
    }

    public function test_removing_a_file_goes_back_to_the_page(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('DELETE', '/api/v1/documents/'.A::id('page').'/files/'.A::id('rulesFile'), 204, null);

        $this->delete('/admin/pages/'.A::id('page').'/files/'.A::id('rulesFile'))->assertRedirect('/admin/pages/'.A::id('page'));

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/documents/'.A::id('page').'/files/'.A::id('rulesFile')));
        $this->assertSame('The file was removed. Its bytes are not kept.', session('admin.done'));
    }

    public function test_a_new_text_saved_in_the_modal_closes_into_the_head_the_facts_and_the_text_redrawn(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url('/admin/pages/'.A::id('page'));
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page(['version' => 4, 'body' => 'Read it twice.']));
        $this->api->answer('POST', '/api/v1/documents/'.A::id('page').'/versions', 201, self::page(['version' => 4]));

        $this->call('PATCH', '/admin/pages/'.A::id('page'), ['title' => 'Sample shop rules', 'body' => 'Read it twice.', 'audience' => 'goodStanding', 'fromVersion' => '3', 'idempotencyKey' => str_repeat('k', 32)], [], [], InPlace::fromModal($shown))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $shown);
        $html = (string) $this->get($shown, InPlace::read(ShowPage::PAGE))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowPage::PAGE);
        $this->assertStringContainsString('>Sample shop rules</h1>', $parts['pageHead']);
        $this->assertStringContainsString('Version 4', $parts['pageFacts']);
        $this->assertStringContainsString('Read it twice.', $parts['pageBody']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The page was saved as version 4.</div>', $html);
    }

    public function test_remove_in_place_redraws_the_files_and_the_text_and_a_refusal_stands_in_the_files_card(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url('/admin/pages/'.A::id('page'));
        $this->api->answer('DELETE', '/api/v1/documents/'.A::id('page').'/files/'.A::id('rulesFile'), 204, null);
        $this->api->answer('DELETE', '/api/v1/documents/'.A::id('page').'/files/'.A::id('mapFile'), 403, A::refusal('permissionMissing', 'You may not manage pages.', [], 'messages.document.manage'));

        $this->call('DELETE', '/admin/pages/'.A::id('page').'/files/'.A::id('rulesFile'), [], [], [], InPlace::pressed(ShowPage::FILES, $shown))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $shown);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page(['files' => [self::file('mapFile', 'map.png', 'png')]]));
        $removed = (string) $this->get($shown, InPlace::read(ShowPage::FILES))->assertOk()->getContent();
        $this->call('DELETE', '/admin/pages/'.A::id('page').'/files/'.A::id('mapFile'), [], [], [], InPlace::pressed(ShowPage::FILES, $shown))->assertRedirect($shown);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page(['files' => [self::file('mapFile', 'map.png', 'png')]]));
        $refused = (string) $this->get($shown, InPlace::read(ShowPage::FILES))->assertOk()->getContent();

        $files = InPlace::part($removed, 'pageFiles');
        $this->assertStringNotContainsString('rules.pdf', $files);
        $this->assertSame(1, substr_count($files, 'data-testid="removeFile"'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The file was removed. Its bytes are not kept.</div>', $removed);
        $this->assertMatchesRegularExpression('#You may not manage pages\..*data-testid="pageFile"#s', InPlace::part($refused, 'pageFiles'), 'The refusal stands in the files\' card, above the rows.');
        $this->assertStringNotContainsString('data-mh-notice', InPlace::part($refused, 'pageFiles'));
    }

    public function test_a_file_added_in_the_modal_closes_into_the_files_redrawn(): void
    {
        $this->signInHolding(self::MANAGER);
        $shown = url('/admin/pages/'.A::id('page'));
        $this->api->answer('PUT', '/api/v1/documents/'.A::id('page').'/fileNames/plan.pdf', 200, self::file('planFile', 'plan.pdf', 'pdf'));

        $this->call('POST', '/admin/pages/'.A::id('page').'/files', ['name' => ''], [], ['file' => UploadedFile::fake()->createWithContent('plan.pdf', "%PDF-1.7\nsample")], InPlace::fromModal($shown))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $shown);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page(['files' => [self::file('planFile', 'plan.pdf', 'pdf')]]));
        $html = (string) $this->get($shown, InPlace::read(ShowPage::FILES))->assertOk()->getContent();

        $this->assertStringContainsString('plan.pdf', InPlace::part($html, 'pageFiles'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">plan.pdf was added to the page.</div>', $html);
    }

    public function test_a_person_who_may_only_see_pages_is_drawn_each_change_disabled_inside_its_part(): void
    {
        $this->signInHolding(['messages.document.viewAll']);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());

        $html = (string) $this->get('/admin/pages/'.A::id('page'))->assertOk()->getContent();

        foreach (['editPage', 'addFile', 'retirePage'] as $control) {
            $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="'.$control.'">/', InPlace::part($html, 'pageHead'), $control);
        }
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="removeFile">/', InPlace::part($html, 'pageFiles'));
    }

    public function test_delete_is_a_page_of_its_own(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());

        $html = (string) $this->get('/admin/pages/'.A::id('page'))->assertOk()->getContent();

        $this->assertStringContainsString('action="'.url('/admin/pages/'.A::id('page')).'" data-mh-page >', $html);
    }

    public function test_a_file_is_given_as_an_attachment_and_never_as_a_page(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answerFile('GET', '/api/v1/documents/'.A::id('page').'/files/'.A::id('rulesFile'), '<html><script>alert(1)</script></html>', 'text/html', 'rules.html');
        $this->api->answerFile('GET', '/api/v1/documents/'.A::id('page').'/files/'.A::id('mapFile'), "\x89PNG\r\n\x1a\nmap", 'image/png', 'map.png');

        $file = $this->get('/admin/pages/'.A::id('page').'/files/'.A::id('rulesFile'));
        $picture = $this->get('/admin/pages/'.A::id('page').'/files/'.A::id('mapFile'));

        $file->assertOk()->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('Content-Disposition', 'attachment; filename="rules.html"');
        $this->assertStringContainsString('no-store', (string) $file->headers->get('Cache-Control'));
        $picture->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_the_versions_are_listed_first_first_each_a_link_with_who_made_it(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page'), 200, self::page());
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page').'/versions', 200, A::list([
            self::version(1, ['files' => [['id' => A::id('rulesFile'), 'name' => 'rules.pdf', 'type' => 'pdf', 'sizeBytes' => 900, 'bytesKept' => false]]]),
            self::version(2, ['madeByPersonId' => null]),
        ], 'moreVersions'));

        $page = $this->get('/admin/pages/'.A::id('page').'/versions');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Versions of Sample shop rules', 'Sample shop rules', 'Edit', 'Overview', 'Versions', 'The page stands at version 3.', 'Version', 'Title', 'Files', 'Made by', 'Saved']);
        $page->assertSee('href="'.url('/admin/pages/'.A::id('page')).'" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab', false)->assertSee('id="tabPanel" data-mh-part', false);
        $page->assertSeeInOrder(['Version 1', 'Sample shop rules', '1', 'Who made it', 'Version 2', '0', 'An integration key']);
        $page->assertDontSee('Who could see it');
        $page->assertSee('href="'.url('/admin/pages/'.A::id('page').'/versions/1').'"', false);
        $page->assertSee('href="'.url('/admin/people/'.A::id('writer')).'"', false);
        $page->assertSee('href="'.url('/admin/pages/'.A::id('page').'/versions?cursor=moreVersions').'"', false);
    }

    public function test_a_version_is_read_only_and_says_which_bytes_are_not_kept(): void
    {
        $this->signInHolding(self::MANAGER);
        $body = '![old map](file:'.A::id('mapFile').') and [rules](file:'.A::id('rulesFile').")\n";
        $this->api->answer('GET', '/api/v1/documents/'.A::id('page').'/versions/2', 200, self::version(2, ['body' => $body, 'files' => [
            ['id' => A::id('rulesFile'), 'name' => 'rules.pdf', 'type' => 'pdf', 'sizeBytes' => 900, 'bytesKept' => true],
            ['id' => A::id('mapFile'), 'name' => 'map.png', 'type' => 'png', 'sizeBytes' => 2500000, 'bytesKept' => false],
        ]]));

        $page = $this->get('/admin/pages/'.A::id('page').'/versions/2');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $page->assertSeeInOrder(['Sample shop rules, version 2', 'Saved', 'the person who made it']);
        $page->assertDontSee('Shown to');
        $this->assertStringContainsString('![old map](file:'.A::id('mapFile').')', $html, 'A picture whose bytes are not kept shows as typed.');
        $this->assertStringContainsString('<a href="'.url('/admin/pages/'.A::id('page').'/files/'.A::id('rulesFile')).'" download>rules</a>', $html);
        $page->assertSeeInOrder(['rules.pdf', 'PDF document', '900 bytes', 'map.png', 'Not kept: it was replaced or removed since.', 'PNG picture', '2.5 MB']);
        $page->assertSee('href="'.url('/admin/pages/'.A::id('page').'/versions/1').'"', false);
        foreach (['<form', 'data-mh-modal '] as $offer) {
            $this->assertStringNotContainsString($offer.' class="mh-modal__form"', $html, 'A version offers nothing to change.');
        }
    }
}
