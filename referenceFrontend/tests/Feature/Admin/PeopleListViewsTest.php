<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Lists\ListViewForms;
use App\Services\Admin\AdminFeedback;
use App\Support\Kit\NoPermission;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The saved views of the list of people and its Export (docs/design.md ADM-1, REP-3, REP-7, SEC-10): the
 * Views menu's built-in views, then every saved view in one list by name, the open one ticked; a view's
 * link carrying its filters, its order and its id, which the bar's form carries on and the list's
 * operation is never sent; Share, Unshare and Delete on a row of the person's own, and "Shared by" on
 * another's; Save view and Save as new view at the foot, each sending what the address holds; Export in
 * the header with the address's filters and order; each control drawn disabled without its permission;
 * and every part working with script off.
 */
final class PeopleListViewsTest extends AdminTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    private const string PEOPLE = '/api/v1/people';

    private const string VIEWS = '/api/v1/savedViews';

    private const string LIST = 'http://localhost/admin/people';

    private const string MINE = 'MineMineMineMineMine01';

    private const string THEIRS = 'TheirsTheirsTheirsThe01';

    /** What a person who keeps views and runs reports, and is shown every field of the list, holds. */
    private const array KEEPS_VIEWS = [
        PermissionKey::MembersPersonList, PermissionKey::MembersPersonView, PermissionKey::MembersMembershipView,
        PermissionKey::MembersPlanView, PermissionKey::MoneyPaymentMethodView,
        PermissionKey::ReportsReportRun,
    ];

    public function test_the_views_menu_lists_the_built_in_views_then_every_saved_view_in_one_list_by_name(): void
    {
        $this->listed([
            self::savedView(self::THEIRS, 'Their suspended', ['suspended' => 'true', 'search' => 'ada'], null, false, 'Sample Sharer'),
            self::savedView(self::MINE, 'My lapsed', ['standing' => 'lapsed', 'suspended' => 'false'], '-displayName', true),
            self::savedView('NamelessNamelessName01', 'Anonymous', ['standing' => 'grace'], null, false),
        ]);

        $views = self::views((string) $this->get('/admin/people')->assertOk()->getContent());

        $this->assertSame([['reportKey' => 'peopleList', 'mine' => 'false', 'limit' => '200']], array_column($this->api->callsTo('GET', self::VIEWS), 'query'), 'The person\'s own and the shared views of the list\'s report.');
        $this->assertStringNotContainsString('mh-bar__heading', $views, 'No group has a heading.');
        $this->assertLessThan(strpos($views, '<hr class="mh-bar__divider">'), strpos($views, '>No sign-in<span class="mh-bar__builtIn"'), 'The built-in views, then a rule.');
        $this->assertLessThan(strpos($views, 'My lapsed'), strpos($views, 'Anonymous'), 'One list by name, the person\'s own among the shared.');
        $this->assertLessThan(strpos($views, 'Their suspended'), strpos($views, 'My lapsed'));
        $this->assertStringContainsString('href="'.self::LIST.'?standing=lapsed&amp;suspended=no&amp;sort=-displayName&amp;view='.self::MINE.'" data-mh-target="listBar listResults listExport" >My lapsed</a>', $views, 'A view\'s link carries its filters as the list writes them, its order and its id.');
        $their = self::between($views, 'data-testid="view-'.self::THEIRS.'"', '</div>');
        $this->assertStringContainsString('<span class="mh-bar__by text-secondary">Shared by Sample Sharer</span>', $their);
        $this->assertStringNotContainsString('<form', $their, 'Another person\'s view carries no control.');
        $this->assertStringContainsString('<span class="mh-bar__by text-secondary">Shared</span>', self::between($views, 'data-testid="view-NamelessNamelessName01"', '</div>'), 'Shared, where the API does not name its maker.');
        $mine = self::between($views, 'data-testid="view-'.self::MINE.'"', 'data-testid="view-'.self::THEIRS.'"');
        $this->assertStringContainsString('action="http://localhost/admin/listViews/'.self::MINE.'/sharing"', $mine);
        $this->assertStringContainsString('<input type="hidden" name="shared" value="0">', $mine);
        $this->assertStringNotContainsString('data-testid="builtInView"', $mine.$their, 'A saved view carries no gear: only a built-in view does.');
        $this->assertStringNotContainsString('aria-describedby', $mine.$their);
        $this->assertStringContainsString('>Unshare</button>', $mine, 'A shared view of the person\'s own offers Unshare.');
        $this->assertMatchesRegularExpression('#<summary class="btn btn-outline-danger btn-sm">×</summary>#', $mine);
        $this->assertStringContainsString('Delete this view?', $mine);
        $this->assertStringNotContainsString('Edit', $views);
        $this->assertStringNotContainsString('Update', $views);
        $this->assertLessThan(strpos($views, 'Save as new view…'), strpos($views, 'Their suspended'), 'Save as new view is at the foot.');
    }

    public function test_with_no_saved_view_the_menu_says_so(): void
    {
        $this->listed([]);

        $views = self::views((string) $this->get('/admin/people')->assertOk()->getContent());

        $this->assertStringContainsString('<p class="mh-bar__empty text-secondary" data-testid="noSavedViews">No saved views yet</p>', $views);
        $this->assertStringContainsString('>Save as new view…</a>', $views);
        $this->assertStringNotContainsString('data-testid="saveView"', $views, 'Save view only while the open view is the person\'s own.');
    }

    /**
     * Each address, and what the Views button says at it.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function buttonWords(): array
    {
        return [
            'a built-in view, before an own view of the same filters' => ['?standing=lapsed', 'View: Lapsed'],
            'an own view, before a shared view of the same filters' => ['?standing=grace&sort=displayName', 'View: Mine in grace'],
            'a shared view' => ['?hasChatAccount=yes', 'View: Shared chat'],
            'a view named by its id, its filters changed since' => ['?standing=good&view=TheirsGraceTheirsGra01', 'View: Shared grace'],
            'no view' => ['?standing=good&sort=displayName', 'Views'],
        ];
    }

    #[DataProvider('buttonWords')]
    public function test_the_button_names_the_open_view_and_ticks_it(string $query, string $words): void
    {
        $this->listed([
            self::savedView('MineLapsedMineLapsed01', 'Mine lapsed', ['standing' => 'lapsed'], null, true),
            self::savedView(self::MINE, 'Mine in grace', ['standing' => 'grace'], 'displayName', true),
            self::savedView('TheirsGraceTheirsGra01', 'Shared grace', ['standing' => 'grace'], 'displayName', false),
            self::savedView(self::THEIRS, 'Shared chat', ['hasChatAccount' => 'true'], null, false),
        ]);

        $views = self::views((string) $this->get('/admin/people'.$query.'&cursor=pageTwo')->assertOk()->getContent());

        $this->assertStringContainsString('<summary class="btn btn-outline-secondary">'.$words.'<', $views, 'The page is left out.');
        $this->assertSame($words === 'Views' ? 0 : 1, substr_count($views, 'aria-current="true"'), 'The open view, at most one, is ticked.');
    }

    public function test_the_form_carries_the_open_views_id_which_is_never_sent_to_the_list_and_one_not_the_persons_is_dropped(): void
    {
        $this->listed([self::savedView(self::MINE, 'Mine', ['standing' => 'lapsed'], null, true)]);

        $page = (string) $this->get('/admin/people?standing=good&view='.self::MINE)->assertOk()->getContent();

        $this->assertStringContainsString('<input type="hidden" name="view" value="'.self::MINE.'">', self::between($page, '<form method="get"', '</form>'));
        $this->assertSame(['standing' => 'good'], $this->api->callsTo('GET', self::PEOPLE)[0]['query'], 'The view\'s id filters nothing.');
        $this->assertStringContainsString('<summary class="btn btn-outline-secondary">View: Mine<', self::views($page));
        $this->get('/admin/people?standing=good&view='.self::THEIRS)->assertStatus(303)->assertRedirect(self::LIST.'?standing=good');
        $this->assertStringNotContainsString('name="view"', self::between((string) $this->get('/admin/people?standing=good')->getContent(), '<form method="get"', '</form>'));
    }

    public function test_save_view_saves_the_addresss_filters_and_order_into_the_open_own_view_behind_no_confirm_box(): void
    {
        $this->listed([self::savedView(self::MINE, 'Mine', ['standing' => 'lapsed'], null, true), self::savedView(self::THEIRS, 'Theirs', ['standing' => 'grace'], null, false)]);

        $own = self::views((string) $this->get('/admin/people?standing=grace&savedMethod=none&sort=displayName&view='.self::MINE)->assertOk()->getContent());
        $theirs = self::views((string) $this->get('/admin/people?view='.self::THEIRS)->assertOk()->getContent());

        $save = self::between($own, '<form method="post" action="http://localhost/admin/listViews/'.self::MINE.'/filters" data-testid="saveView" data-mh-bar-save data-mh-page>', '</form>');
        $this->assertStringContainsString('<input type="hidden" name="from" value="/admin/people?standing=grace&amp;savedMethod=none&amp;sort=displayName&amp;view='.self::MINE.'">', $save, 'With script off it saves the address as last applied.');
        $this->assertStringContainsString('>Save view</button>', $save);
        $this->assertStringNotContainsString('data-testid="saveView"', $theirs, 'Another person\'s view is not saved into.');

        $this->api->answer('PATCH', self::VIEWS.'/'.self::MINE, 200, self::savedView(self::MINE, 'Mine', ['standing' => 'grace'], 'displayName', true));
        $this->api->answer('PATCH', self::VIEWS.'/'.self::MINE, 200, self::savedView(self::MINE, 'Mine', ['planId' => 'PlanPlanPlanPlanPlan01'], null, true));
        $this->patch('/admin/listViews/'.self::MINE.'/filters', ['etag' => self::TAG, 'from' => '/admin/people?standing=grace&savedMethod=none&sort=displayName&view='.self::MINE])
            ->assertRedirect(self::LIST.'?standing=grace&savedMethod=none&sort=displayName&view='.self::MINE)->assertSessionHas(AdminFeedback::DONE, 'The view was saved.');
        $this->patch('/admin/listViews/'.self::MINE.'/filters', ['etag' => self::TAG, 'from' => '/admin/people?planId=PlanPlanPlanPlanPlan01'])->assertRedirect(self::LIST.'?planId=PlanPlanPlanPlanPlan01');

        $this->assertSame([
            ['sort' => 'displayName', 'parameters' => ['standing' => 'grace', 'savedMethod' => 'none']],
            ['sort' => null, 'parameters' => ['planId' => 'PlanPlanPlanPlanPlan01']],
        ], array_column($this->api->callsTo('PATCH', self::VIEWS.'/'.self::MINE), 'body'), 'The parameters are sent whole, and no order clears the view\'s.');
    }

    public function test_save_as_new_view_saves_the_addresss_filters_and_order_shared_and_goes_back_to_the_list(): void
    {
        $this->listed([]);
        $address = '/admin/people?search=ada&standing=lapsed&suspended=yes&sort=-displayName';

        $views = self::views((string) $this->get($address.'&cursor=pageTwo')->assertOk()->getContent());
        $this->assertStringContainsString('<a class="mh-bar__choice" href="http://localhost/admin/listViews/new?from='.rawurlencode($address).'" data-mh-modal data-mh-page data-mh-bar-save data-testid="saveAsNewView">Save as new view…</a>', $views);

        $form = $this->get('/admin/listViews/new?from='.rawurlencode($address))->assertOk();
        $form->assertSee('<input type="hidden" name="from" value="'.e($address).'">', false);
        $form->assertSee('<input class="form-check-input" type="checkbox" name="shared" value="1" checked>', false);
        $form->assertSee('Share with everyone who can open this list');

        $this->api->answer('POST', self::VIEWS, 201, self::savedView(self::MINE, 'Lapsed Adas', ['standing' => 'lapsed', 'suspended' => 'true', 'search' => 'ada'], '-displayName', true));
        $sent = $this->post('/admin/listViews', ['name' => 'Lapsed Adas', 'shared' => '1', 'from' => $address, 'idempotencyKey' => str_repeat('a', 32)]);

        $sent->assertRedirect(self::LIST.'?search=ada&standing=lapsed&suspended=yes&sort=-displayName&view='.self::MINE)->assertSessionHas(AdminFeedback::DONE, 'The view was saved.');
        $call = $this->api->callsTo('POST', self::VIEWS)[0];
        $this->assertSame(['reportKey' => 'peopleList', 'name' => 'Lapsed Adas', 'shared' => true, 'sort' => '-displayName', 'parameters' => ['search' => 'ada', 'standing' => 'lapsed', 'suspended' => 'true']], $call['body']);
        $this->assertSame(str_repeat('a', 32), $call['headers']['Idempotency-Key']);
    }

    public function test_a_copy_saved_from_an_open_view_is_then_the_open_view_and_save_view_changes_it(): void
    {
        $copy = 'CopyCopyCopyCopyCopy01';
        $this->listed([self::savedView(self::MINE, 'Mine', ['standing' => 'lapsed'], null, true), self::savedView($copy, 'Copy', ['standing' => 'grace'], null, true)]);
        $this->api->answer('POST', self::VIEWS, 201, self::savedView($copy, 'Copy', ['standing' => 'grace'], null, true));

        $sent = $this->post('/admin/listViews', ['name' => 'Copy', 'shared' => '1', 'from' => '/admin/people?standing=grace&view='.self::MINE, 'idempotencyKey' => str_repeat('d', 32)]);

        $sent->assertRedirect(self::LIST.'?standing=grace&view='.$copy);
        $views = self::views((string) $this->get('/admin/people?standing=grace&view='.$copy)->assertOk()->getContent());
        $this->assertStringContainsString('<summary class="btn btn-outline-secondary">View: Copy<', $views);
        $this->assertStringContainsString('action="http://localhost/admin/listViews/'.$copy.'/filters" data-testid="saveView"', $views, 'Save view then saves into the copy.');
        $this->assertStringNotContainsString('listViews/'.self::MINE.'/filters', $views);
    }

    public function test_deleting_the_open_view_goes_back_without_it_and_says_it_was_deleted(): void
    {
        $this->listed([]);
        $this->api->answer('DELETE', self::VIEWS.'/'.self::MINE, 204);

        $sent = $this->delete('/admin/listViews/'.self::MINE, ['etag' => self::TAG, 'from' => '/admin/people?standing=lapsed&view='.self::MINE]);

        $sent->assertRedirect(self::LIST.'?standing=lapsed');
        $this->get('/admin/people?standing=lapsed')->assertOk()->assertSee('The view was deleted.');
    }

    public function test_save_as_new_view_not_shared_and_with_no_order_sends_so(): void
    {
        $this->holding(...self::KEEPS_VIEWS);
        $this->api->answer('POST', self::VIEWS, 201, self::savedView(self::MINE, 'Mine', ['hasSignIn' => 'false'], null, true));

        $this->post('/admin/listViews', ['name' => 'Mine', 'from' => '/admin/people?hasSignIn=no', 'idempotencyKey' => str_repeat('b', 32)])->assertRedirect(self::LIST.'?hasSignIn=no&view='.self::MINE);

        $this->assertSame(['reportKey' => 'peopleList', 'name' => 'Mine', 'shared' => false, 'parameters' => ['hasSignIn' => 'false']], $this->api->callsTo('POST', self::VIEWS)[0]['body']);
    }

    public function test_a_name_taken_is_kept_on_the_form_with_what_was_entered(): void
    {
        $this->holding(...self::KEEPS_VIEWS);
        $this->api->answer('POST', self::VIEWS, 409, self::refusal('savedViewNameTaken', 'You already have a view of this list by that name.', ['name' => 'You already have a view of this list by that name.']));
        $address = '/admin/people?standing=lapsed';

        $sent = $this->post('/admin/listViews', ['name' => 'Lapsed', 'from' => $address, 'idempotencyKey' => str_repeat('c', 32)]);

        $sent->assertRedirect('http://localhost/admin/listViews/new?from='.rawurlencode($address));
        $form = $this->get('/admin/listViews/new?from='.rawurlencode($address))->assertOk();
        $form->assertSee('You already have a view of this list by that name.');
        $form->assertSee('value="Lapsed"', false);
        $form->assertSee('<input class="form-check-input" type="checkbox" name="shared" value="1" >', false);
    }

    public function test_share_and_unshare_are_one_press_each_and_go_back_to_the_list(): void
    {
        $this->listed([self::savedView(self::MINE, 'Mine', ['standing' => 'lapsed'], null, true, null, false)]);
        $this->assertStringContainsString('>Share</button>', self::views((string) $this->get('/admin/people')->assertOk()->getContent()), 'A view not shared offers Share.');
        $this->api->answer('PATCH', self::VIEWS.'/'.self::MINE, 200, self::savedView(self::MINE, 'Mine', ['standing' => 'lapsed'], null, true));
        $this->api->answer('PATCH', self::VIEWS.'/'.self::MINE, 200, self::savedView(self::MINE, 'Mine', ['standing' => 'lapsed'], null, true, null, false));

        $this->patch('/admin/listViews/'.self::MINE.'/sharing', ['etag' => self::TAG, 'shared' => '1', 'from' => '/admin/people?standing=lapsed&view='.self::MINE])
            ->assertRedirect(self::LIST.'?standing=lapsed&view='.self::MINE)->assertSessionHas(AdminFeedback::DONE, 'The view is shared.');
        $this->patch('/admin/listViews/'.self::MINE.'/sharing', ['etag' => self::TAG, 'shared' => '0', 'from' => '/admin/people'])->assertSessionHas(AdminFeedback::DONE, 'The view is no longer shared.');

        $this->assertSame([['shared' => true], ['shared' => false]], array_column($this->api->callsTo('PATCH', self::VIEWS.'/'.self::MINE), 'body'));
    }

    public function test_each_views_share_goes_with_its_own_tag_and_after_a_change_since_only_that_view_keeps_the_tag_it_sent(): void
    {
        $this->holding(...self::KEEPS_VIEWS);
        $second = 'SecondSecondSecondSec01';
        $drawn = '"r00000000000000000000000000000001"';
        $other = '"r00000000000000000000000000000002"';
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan('PlanPlanPlanPlanPlan01')]));
        $this->api->answer('GET', self::VIEWS, 200, self::page([
            ['etag' => $drawn] + self::savedView(self::MINE, 'Mine', ['standing' => 'lapsed'], null, true, null, false),
            ['etag' => $other] + self::savedView($second, 'Second', ['standing' => 'grace'], null, true, null, false),
        ]));
        $this->api->answer('PATCH', self::VIEWS.'/'.self::MINE, 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', self::VIEWS, 200, self::page([
            ['etag' => '"r0000000000000000000000000000beef"'] + self::savedView(self::MINE, 'Mine', ['standing' => 'lapsed'], null, true, null, false),
            ['etag' => $other] + self::savedView($second, 'Second', ['standing' => 'grace'], null, true, null, false),
        ]));
        $viewTag = static fn (string $html, string $id): string => preg_match('#data-testid="view-'.$id.'".*?name="etag" value="([^"]*)"#s', $html, $found) === 1 ? html_entity_decode($found[1]) : '';

        $first = (string) $this->get('/admin/people')->assertOk()->getContent();
        $this->patch('/admin/listViews/'.self::MINE.'/sharing', ['etag' => $drawn, ListViewForms::VIEW_FIELD => self::MINE, 'shared' => '1', 'from' => '/admin/people'])->assertRedirect(self::LIST);
        $again = (string) $this->get('/admin/people')->assertOk()->getContent();

        $this->assertSame([$drawn, $other], [$viewTag($first, self::MINE), $viewTag($first, $second)]);
        $this->assertSame($drawn, $this->api->callsTo('PATCH', self::VIEWS.'/'.self::MINE)[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $again);
        $this->assertSame([$drawn, $other], [$viewTag($again, self::MINE), $viewTag($again, $second)], 'The refused view keeps the tag it sent; the other carries its own.');
    }

    public function test_a_refused_share_is_drawn_as_the_pages_notice_so_a_press_in_place_says_it(): void
    {
        $this->listed([self::savedView(self::MINE, 'Mine', ['standing' => 'lapsed'], null, true, null, false)]);
        $this->api->answer('PATCH', self::VIEWS.'/'.self::MINE, 404, self::refusal('notFound', 'There is no such view.'));

        $this->patch('/admin/listViews/'.self::MINE.'/sharing', ['etag' => self::TAG, 'shared' => '1', 'from' => '/admin/people'])->assertRedirect(self::LIST);
        $html = (string) $this->get('/admin/people')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="refusal" data-code="notFound" data-mh-notice\s*>#', $html, 'The refusal is marked a notice, which the parts\' script says.');
        $this->assertStringContainsString('There is no such view.', $html);
    }

    public function test_delete_removes_the_view_and_goes_back_to_the_list(): void
    {
        $this->holding(...self::KEEPS_VIEWS);
        $this->api->answer('DELETE', self::VIEWS.'/'.self::MINE, 204);

        $this->delete('/admin/listViews/'.self::MINE, ['etag' => self::TAG, 'from' => '/admin/people?standing=lapsed'])
            ->assertRedirect(self::LIST.'?standing=lapsed')->assertSessionHas(AdminFeedback::DONE, 'The view was deleted.');

        $this->assertCount(1, $this->api->callsTo('DELETE', self::VIEWS.'/'.self::MINE));
    }

    public function test_a_form_whose_address_is_no_list_that_keeps_views_sends_nothing(): void
    {
        $this->holding(...self::KEEPS_VIEWS);

        $this->delete('/admin/listViews/'.self::MINE, ['etag' => self::TAG, 'from' => '/admin/disputes?state=open'])->assertNotFound();

        $this->assertSame([], $this->api->callsTo('DELETE', self::VIEWS.'/'.self::MINE));
    }

    public function test_export_is_one_button_in_the_header_that_runs_the_report_with_the_addresss_filters_and_order(): void
    {
        $this->listed([]);

        $page = (string) $this->get('/admin/people?search=ada&suspended=yes&sort=-createdAt&cursor=pageTwo')->assertOk()->getContent();

        $export = self::between($page, '<form method="post" action="http://localhost/admin/reports/peopleList/export"', '</form>');
        $this->assertLessThan(strpos($page, 'data-testid="listBar"'), strpos($page, 'reports/peopleList/export'), 'Export is in the page\'s header, over the bar.');
        $this->assertStringContainsString('<input type="hidden" name="parameters[search]" value="ada">', $export);
        $this->assertStringContainsString('<input type="hidden" name="parameters[suspended]" value="true">', $export, 'A yes or no as the report takes it.');
        $this->assertStringContainsString('<input type="hidden" name="sort" value="-createdAt">', $export);
        $this->assertStringContainsString('<input type="hidden" name="list" value="/admin/people">', $export);
        $this->assertStringNotContainsString('data-testid="savedViews"', $page, 'The header offers no Saved views.');
        $this->assertStringNotContainsString('>Save view</a>', $page);

        $this->api->answer('POST', '/api/v1/reports/peopleList/runs', 202, ['id' => 'RunRunRunRunRunRunRun01', 'etag' => '"rdb5dfcf9b308c8b16229c2348b98eb3d"', 'reportKey' => 'peopleList', 'state' => 'waiting', 'from' => '2030-01-15', 'to' => '2030-01-15', 'comparePrevious' => false, 'groupBy' => null, 'parameters' => ['search' => 'ada'], 'sort' => '-createdAt', 'createdAt' => self::at('now'), 'finishedAt' => null, 'result' => null]);
        $this->post('/admin/reports/peopleList/export', ['parameters' => ['search' => 'ada', 'suspended' => 'true'], 'sort' => '-createdAt', 'list' => '/admin/people'])->assertStatus(303);

        $this->assertSame(['sort' => '-createdAt', 'parameters' => ['search' => 'ada', 'suspended' => 'true']], $this->api->callsTo('POST', '/api/v1/reports/peopleList/runs')[0]['body']);
    }

    public function test_export_is_drawn_disabled_without_its_permission(): void
    {
        $this->holding(PermissionKey::MembersPersonList, PermissionKey::MembersPersonView, PermissionKey::MembersMembershipView);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));

        $page = (string) $this->get('/admin/people')->assertOk()->getContent();

        $this->assertStringContainsString('disabled title="'.NoPermission::WORDS.'" data-testid="exportForm">Export', $page);
        $this->assertStringNotContainsString('action="http://localhost/admin/reports/peopleList/export"', $page);
    }

    public function test_an_admin_whose_role_gives_what_it_gives_keeps_views_of_the_list(): void
    {
        $byRole = array_values(array_filter(PermissionKey::cases(), static fn (PermissionKey $permission): bool => $permission !== PermissionKey::ReportsSavedViewOwn));
        $this->holding(...$byRole);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));
        $this->api->always('GET', '/api/v1/courses', 200, self::page([]));
        $this->api->always('GET', self::VIEWS, 200, self::page([self::savedView(self::MINE, 'Mine', ['standing' => 'lapsed'], null, true)]));

        $views = self::views((string) $this->get('/admin/people')->assertOk()->getContent());

        $this->assertMatchesRegularExpression('#<a class="mh-bar__choice" href="[^"]+" data-mh-modal data-mh-page data-mh-bar-save data-testid="saveAsNewView">Save as new view…</a>#', $views, 'No role gives keeping one\'s own views, and every person keeps them.');
        $this->assertStringContainsString('>Mine</a>', $views);
        $this->assertStringContainsString('>Unshare</button>', $views);
        $this->assertStringNotContainsString('disabled', $views);
    }

    public function test_with_script_off_each_view_is_a_link_and_each_of_its_controls_a_form_of_its_own_outside_the_bars_form(): void
    {
        $this->listed([self::savedView(self::MINE, 'Mine', ['standing' => 'lapsed'], null, true)]);

        $response = $this->get('/admin/people?standing=lapsed&view='.self::MINE)->assertOk();

        $views = self::views((string) $response->getContent());
        $this->assertStringContainsString('View: Mine', $views);
        $this->assertSame(substr_count($views, '<details '), substr_count($views, '<summary'));
        $this->assertSame(1, substr_count($views, '<details class="mh-confirm-action"'), 'Delete opens in place with script off.');
        $this->assertSame(3, substr_count($views, '<input type="hidden" name="_method"'), 'Share, Delete and Save view each send their method as a field of an ordinary form.');
        self::assertNothingInline($response);
        $this->get('/admin/listViews/new?from=%2Fadmin%2Fpeople')->assertOk()->assertSee('<form class="mh-modal__form" method="post" action="http://localhost/admin/listViews"', false);
    }

    /**
     * Sign in a person who keeps views, and script the list's reads with these saved views.
     *
     * @param  list<array<string, mixed>>  $views  The saved views listSavedViews answers.
     */
    private function listed(array $views): void
    {
        $this->holding(...self::KEEPS_VIEWS);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan('PlanPlanPlanPlanPlan01')]));
        $this->api->always('GET', self::VIEWS, 200, self::page($views));
    }

    /**
     * A saved view of the people's report, as the API answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  array<string, string>  $parameters  Its parameters.
     * @param  ?string  $sort  Its order.
     * @param  bool  $mine  Whether it is the caller's own.
     * @param  ?string  $by  The name of its maker, for another person's.
     * @param  bool  $shared  Whether it is shared.
     * @return array<string, mixed>
     */
    private static function savedView(string $id, string $name, array $parameters, ?string $sort, bool $mine, ?string $by = null, bool $shared = true): array
    {
        return [
            'id' => $id,
            'etag' => '"r84fe720a95b01122194fced796bbc777"', 'reportKey' => 'peopleList', 'name' => $name, 'groupBy' => null,
            'parameters' => $parameters === [] ? new \stdClass : $parameters, 'sort' => $sort, 'shared' => $shared,
            'madeBy' => $mine ? ['id' => self::ME, 'etag' => '"r0d033ce70c1d04f3704a4cd5c94a6cf8"', 'name' => 'Account Holder'] : ($by === null ? null : ['id' => self::THIRD, 'etag' => '"rbe216f9b67f4382395bb35081061df61"', 'name' => $by]),
            'yours' => ['mayChange' => $mine], 'createdAt' => self::at('-2 days'), 'updatedAt' => self::at('-1 day'),
        ];
    }

    /**
     * The Views menu of the bar, its confirm boxes inside it.
     *
     * @param  string  $html  The page.
     */
    private static function views(string $html): string
    {
        return self::between($html, '<details class="mh-bar__menu" data-testid="views" data-mh-tour-target="barViews">', '<form method="get"');
    }

    /**
     * The part of a page from one text to the next text after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part begins.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page draws '.$from.'.');
        $end = strpos($html, $to, $start + strlen($from));
        self::assertNotFalse($end, 'The page draws '.$to.' after '.$from.'.');

        return substr($html, $start, $end - $start);
    }
}
