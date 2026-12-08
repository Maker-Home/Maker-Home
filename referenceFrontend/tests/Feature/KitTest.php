<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\ApiClient\ClassSummary;
use App\ApiClient\CourseClassReviewPicture;
use App\Enums\CalendarSeats;
use App\Enums\CalendarShow;
use App\Enums\CalendarTone;
use App\Enums\CalendarView;
use App\Support\Calendar\CalendarEvent;
use App\Support\Calendar\CalendarMark;
use App\Support\Calendar\CalendarQuery;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The frontend's own kit (resources/views/components): the page shell and its width rule, the menus,
 * the switch, the account menu, cards, tiles, tables, filters and the calendar, each drawn as a layout or
 * a page draws it; and the component page that shows them, in each face's layout and in the kit's own
 * shell in each area.
 */
final class KitTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The kit's pages read the organization, whose currency the samples are priced in.
        $this->app->instance(ApiTransport::class, (new ScriptedApi)->always('GET', '/api/v1/organization', 200, A::organization()));
    }

    /**
     * Now, as the calendar is drawn in it.
     */
    private static function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * A line of the calendar some days from now.
     *
     * @param  int  $days  How many days from today it is.
     * @param  string  $title  Its title.
     * @param  list<string>  $meets  Every day it meets on, as `Y-m-d`; none for its first alone.
     */
    private static function event(int $days, string $title, array $meets = []): CalendarEvent
    {
        $starts = self::today()->modify('+'.$days.' days')->setTime(18, 30);

        return new CalendarEvent('/events/'.$days, 'Class', CalendarTone::Teaching, $title, $starts, $starts->modify('+2 hours'), 'Room one', '5 seats left', CalendarSeats::Few, '40.00 USD', 'members free', 'Details', false, marks: [new CalendarMark('Moved', CalendarTone::Lacking)], days: $meets);
    }

    public function test_a_menu_down_the_side_is_entries_and_groups_with_the_page_marked(): void
    {
        $view = $this->blade(<<<'BLADE'
            <x-menu variant="side" label="Admin screens" testid="adminNavigation">
                <x-menu.entry href="/admin" label="Home" current />
                <x-menu.group label="People" open>
                    <x-menu.entry href="/admin/people" label="People" />
                </x-menu.group>
                <x-menu.group label="System">
                    <x-menu.entry href="/admin/jobs" label="Jobs" />
                </x-menu.group>
            </x-menu>
            BLADE);

        $html = (string) $view;
        $this->assertMatchesRegularExpression('#<nav class="mh-menu mh-menu--side" id="menu"\s+data-testid="adminNavigation"\s+aria-label="Admin screens">#', $html);
        $this->assertStringContainsString('<a class="nav-link" href="/admin"  aria-current="page" ><span class="nav-link-title">Home</span></a>', $html);
        $this->assertMatchesRegularExpression('#<details class="mh-menu__group"\s+open\s*>\s*<summary>\s*<span class="mh-menu__heading">People</span>#', $html);
        $this->assertMatchesRegularExpression('#<details class="mh-menu__group"\s*>\s*<summary>\s*<span class="mh-menu__heading">System</span>#', $html);
        $this->assertSame(1, substr_count($html, 'aria-current'));
        $view->assertSeeInOrder(['Home', 'People', 'People', 'System', 'Jobs']);
    }

    public function test_a_menu_along_the_top_draws_the_switch_first_and_an_offline_entry_greyed(): void
    {
        $view = $this->blade(<<<'BLADE'
            <x-menu label="Your pages" testid="portalNavigation">
                <x-slot:before><x-area-switch area="member" testid="areaSwitchInMenu" /></x-slot:before>
                <x-menu.entry label="Home" disabled />
            </x-menu>
            BLADE);

        $html = (string) $view;
        $this->assertStringContainsString('class="mh-menu mh-menu--top"', $html);
        $view->assertSeeInOrder(['mh-menu__before', 'areaSwitchInMenu', 'Home'], false);
        $this->assertStringContainsString('<span class="nav-link disabled" aria-disabled="true"><span class="nav-link-title">Home</span></span>', $html);
        $this->assertStringNotContainsString('href="/portal"><span class="nav-link-title">', $html);
    }

    public function test_a_menu_stands_only_along_the_top_or_down_the_side(): void
    {
        $this->expectException(\Throwable::class);

        $this->blade('<x-menu variant="corner" label="Pages" />')->assertSee('never');
    }

    public function test_the_switch_is_two_links_with_the_side_the_person_is_on_filled(): void
    {
        $member = (string) $this->blade('<x-area-switch area="member" />');
        $admin = (string) $this->blade('<x-area-switch area="admin" />');

        $this->assertStringContainsString('aria-label="Switch between the public pages and the admin pages"', $member);
        $this->assertStringContainsString('<a href="'.route('portal.home').'"  aria-current="true" >Public</a>', $member);
        $this->assertStringContainsString('<a href="'.route('admin.home').'" >Admin</a>', $member);
        $this->assertStringContainsString('<a href="'.route('admin.home').'"  aria-current="true" >Admin</a>', $admin);
        $this->assertStringContainsString('data-testid="areaSwitch"', $admin);
    }

    public function test_the_switch_stands_on_one_of_two_sides(): void
    {
        $this->expectException(\Throwable::class);

        $this->blade('<x-area-switch area="public" />')->assertSee('never');
    }

    public function test_the_account_menu_says_who_you_are_and_holds_your_security_and_signing_out(): void
    {
        $view = $this->blade(<<<'BLADE'
            <x-account-menu name="Sample Person" email="someone@example.org">
                <x-menu.entry href="/portal/profile" label="Profile" />
            </x-account-menu>
            BLADE);

        $html = (string) $view;
        $this->assertStringContainsString('<details class="dropdown mh-dropdown mh-dropdown--end" data-testid="accountMenu">', $html, 'The account menu is the kit\'s dropdown button, its list at its right edge.');
        $this->assertStringContainsString('<summary class="btn btn-outline-primary mh-account__toggle"><span class="mh-account__mark"', $html);
        $this->assertMatchesRegularExpression('#<span class="mh-account__mark" aria-hidden="true">\s*SP\s*</span>#', $html);
        $view->assertSeeInOrder(['Sample Person', 'someone@example.org', 'Profile', 'Sign-in and security', 'Sign out']);
        $this->assertStringContainsString('href="'.route('signIn.security').'" data-testid="signInAndSecurity"', $html);
        $this->assertMatchesRegularExpression('#<form method="post" action="'.preg_quote(route('signOut'), '#').'" class="mh-account__out" data-mh-sign-out>\s*<input type="hidden" name="_token"#', $html);
    }

    public function test_an_account_menu_with_no_name_says_signed_in_with_the_mark_of_a_person(): void
    {
        $html = (string) $this->blade('<x-account-menu />');

        $this->assertMatchesRegularExpression('#<span class="mh-account__who-name">Signed in</span>#', $html);
        $this->assertStringContainsString('icon-tabler-user', $html);
        $this->assertStringNotContainsString('mh-account__who-email', $html);
    }

    public function test_the_head_of_a_page_leads_with_its_way_back_title_and_actions(): void
    {
        $view = $this->blade('<x-page-header title="People" back="/admin" back-label="Home">Everyone on record.<x-slot:actions><a href="/admin/people/new">New person</a></x-slot:actions></x-page-header>');

        $view->assertSeeInOrder(['href="/admin"', 'Home', '<h1 class="page-title">People</h1>', 'Everyone on record.', 'mh-page-header__actions', 'New person'], false);
        $bare = (string) $this->blade('<x-page-header title="People" />');
        $this->assertStringNotContainsString('mh-page-header__back', $bare);
        $this->assertStringNotContainsString('mh-page-header__actions', $bare);
        $this->assertStringNotContainsString('mh-page-header__line', $bare);
        $this->assertSame('<h1 class="visually-hidden" data-testid="pageTitle">Home</h1>', trim((string) $this->blade('<x-page-header title="Home" visually-hidden data-testid="pageTitle" />')), 'A head visually hidden is its title alone, heard and not seen.');
    }

    public function test_a_card_in_a_grid_is_labelled_by_its_title_and_links_to_more(): void
    {
        $view = $this->blade('<x-grid><x-card title="Failed jobs" id="jobsCard" href="/admin/jobs/queue" more="All of it" testid="failedJobs"><x-empty>No job has failed.</x-empty></x-card><x-card title="Rows" id="rowsCard" flush level="3"><p>Rows</p></x-card></x-grid>');

        $html = (string) $view;
        $this->assertStringContainsString('<div class="mh-grid">', $html);
        $this->assertMatchesRegularExpression('#aria-labelledby="jobsCard"\s+data-testid="failedJobs"#', $html);
        $this->assertStringContainsString('<h2 class="card-title" id="jobsCard">Failed jobs</h2>', $html);
        $this->assertMatchesRegularExpression('#<a class="mh-card__more" href="/admin/jobs/queue">All of it#', $html);
        $this->assertStringContainsString('<h3 class="card-title" id="rowsCard">Rows</h3>', $html);
        $this->assertMatchesRegularExpression('#</h3>\s*</div>\s*<p>Rows</p>#', $html);
        $view->assertSeeInOrder(['data-testid="empty"', 'No job has failed.'], false);
    }

    public function test_a_grid_drawn_two_up_stands_its_cards_in_two_halves_by_the_stylesheet(): void
    {
        $html = (string) $this->blade('<x-grid class="mt-3" two><x-card title="Tally" id="tallyCard"><p>3</p></x-card><x-card title="Last review" id="reviewCard"><p>None</p></x-card></x-grid>');

        $this->assertStringContainsString('<div class="mh-grid mh-grid--two mt-3">', $html);
        $this->assertMatchesRegularExpression('#@media \(min-width: 48rem\) \{\s*\.mh-grid--two \{\s*grid-template-columns: repeat\(2, minmax\(0, 1fr\)\);#', (string) file_get_contents(public_path('assets/app.css')));
    }

    public function test_a_tile_names_what_it_counts_before_the_figure_as_one_link(): void
    {
        $view = $this->blade('<x-tiles label="Your lists"><x-tile href="/admin/taskLists/a" label="System faults" figure="18" attention testid="taskList-systemFaults" /><x-tile href="/admin/taskLists/b" label="Gone quiet" figure="0" /></x-tiles>');

        $html = (string) $view;
        $this->assertStringContainsString('<ul class="mh-tiles" aria-label="Your lists">', $html);
        $this->assertMatchesRegularExpression('#data-testid="taskList-systemFaults"\s*>\s*<a class="mh-tile mh-tile--attention" href="/admin/taskLists/a">\s*<span class="mh-tile__label">System faults</span>\s*<span class="mh-tile__figure" data-testid="count">18</span>#', $html);
        $this->assertMatchesRegularExpression('#<a class="mh-tile" href="/admin/taskLists/b">#', $html);
    }

    public function test_a_tile_may_carry_a_second_line_and_one_with_nowhere_to_lead_is_no_link(): void
    {
        $html = (string) $this->blade('<x-tiles label="Needs Attention"><x-tile href="/admin/taskLists/a" label="Payments failed" figure="3" note="The oldest is from 6 days ago" attention testid="need-a" /><x-tile label="Later list" figure="1" testid="need-b" /></x-tiles>');

        $this->assertMatchesRegularExpression('#<span class="mh-tile__figure" data-testid="count">3</span>\s*<span class="small text-secondary" data-testid="note">The oldest is from 6 days ago</span>\s*</a>#', $html);
        $this->assertMatchesRegularExpression('#data-testid="need-b"\s*>\s*<div class="mh-tile">#', $html);
        $this->assertSame(1, substr_count($html, '<a '), 'Only the tile with somewhere to lead is a link.');
        $this->assertSame(1, substr_count($html, 'data-testid="note"'), 'A tile with no second line draws none.');
    }

    public function test_the_component_page_shows_a_tile_with_its_progress_under_its_second_line(): void
    {
        $html = (string) $this->get('/components/admin')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="sampleProgress"\s*>\s*<a class="mh-tile" href="[^"]+">\s*<span class="mh-tile__label">Seats filled</span>\s*<span class="mh-tile__figure" data-testid="count">82%</span>\s*<span class="small text-secondary" data-testid="note">41 of 50 seats this week</span>\s*<progress class="progress progress-sm" value="41" max="50" aria-label="Seats filled" data-testid="progress">#', $html);
    }

    public function test_the_component_page_shows_an_item_tile_with_a_picture_and_one_without(): void
    {
        $html = (string) $this->get('/components/portal')->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="itemTiles"', $html);
        $this->assertMatchesRegularExpression('#<a class="mh-item-tile" href="[^"]+" data-testid="sampleItemTile1">\s*<span class="mh-item-tile__picture">\s*<img src="data:image/svg\+xml;base64,[^"]+" width="400" height="300" alt=""#', $html);
        $this->assertMatchesRegularExpression('#data-testid="tilePrice">From \$5\.00</span>\s*<span class="mh-item-tile__units" data-testid="tileUnits">39 of 40 free</span>#', $html);
        $this->assertMatchesRegularExpression('#data-testid="sampleItemTile2">\s*<span class="mh-item-tile__picture">\s*<span class="mh-item-tile__placeholder" data-testid="tileNoPicture"><svg aria-hidden="true"#', $html);
        $this->assertStringContainsString('data-testid="tilePrice">Any amount</span>', $html);
    }

    public function test_a_gallery_draws_each_picture_lazily_as_a_link_to_its_own_page_or_alone_with_what_stands_under_it(): void
    {
        $picture = new CourseClassReviewPicture('galleryPicture000000001', '"rc5d6e7f8091021324354657687980a1b"', 'https://server.invalid/api/v1/courses/galleryCourse000000001/classReviewPictures/galleryPicture000000001', 1600, 1200,
            new ClassSummary('galleryClass0000000001', '"r2b3c4d5e6f708192a3b4c5d6e7f80910"', 'Laser basics', null));

        $html = (string) $this->blade('<x-gallery label="Pictures from classes" testid="sampleGallery"><x-gallery.picture :picture="$picture" href="/classes/galleryCourse000000001/pictures/galleryPicture000000001" alt="Laser basics" public /><x-gallery.picture :picture="$picture" alt="Alone"><span data-testid="underIt">Waiting</span></x-gallery.picture></x-gallery>', ['picture' => $picture]);

        $this->assertStringContainsString('<ul class="mh-gallery" aria-label="Pictures from classes" data-testid="sampleGallery">', $html);
        $this->assertStringContainsString('<a class="mh-gallery__link" href="/classes/galleryCourse000000001/pictures/galleryPicture000000001" data-mh-modal data-mh-page data-testid="galleryPicture">', $html);
        $this->assertStringContainsString('src="/courses/galleryCourse000000001/classReviewPictures/galleryPicture000000001" width="1600" height="1200" alt="Laser basics" loading="lazy"', $html);
        $this->assertSame(1, substr_count($html, 'data-testid="galleryPicture"'), 'A picture with no page of its own is no link.');
        $this->assertMatchesRegularExpression('#alt="Alone" loading="lazy"[^>]*>\s*<span data-testid="underIt">Waiting</span>\s*</li>#', $html, 'What stands under a picture is drawn in its item.');
    }

    public function test_an_empty_state_says_its_sentence_and_offers_one_thing_to_do(): void
    {
        $view = $this->blade('<x-empty icon="calendar-event" testid="calendarEmpty">No results.<x-slot:action><a href="/events">Show everything</a></x-slot:action></x-empty>');

        $view->assertSeeInOrder(['data-testid="calendarEmpty"', 'icon-tabler-calendar-event', '<p class="mh-empty__text">No results.</p>', 'mh-empty__action', 'Show everything'], false);
        $this->assertStringNotContainsString('mh-empty__action', (string) $this->blade('<x-empty>Nothing.</x-empty>'));
    }

    public function test_tabs_link_the_sibling_pages_and_mark_the_one_shown(): void
    {
        $html = (string) $this->blade('<x-tabs label="Jobs pages" :tabs="[\'admin.jobs\' => \'Schedule\', \'admin.jobs.runs\' => \'Runs\']" current="admin.jobs.runs" />');

        $this->assertStringContainsString('<nav class="mh-tabs" aria-label="Jobs pages"  id="tabStrip" data-mh-part >', $html, 'The strip is the part a tab redraws.');
        $this->assertStringContainsString('<a href="'.route('admin.jobs').'" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab  id="tab-admin-jobs"  >Schedule</a>', $html, 'A tab names the parts its page redraws.');
        $this->assertStringContainsString('<a href="'.route('admin.jobs.runs').'" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab  id="tab-admin-jobs-runs"   aria-current="page" >Runs</a>', $html);
    }

    public function test_a_tabs_link_carries_the_query_given_for_its_route(): void
    {
        $html = (string) $this->blade('<x-tabs label="Show" :tabs="[\'admin.payments.index\' => \'All payments\', \'admin.recoveryCases.index\' => \'To recover\']" :queries="[\'admin.recoveryCases.index\' => [\'standing\' => \'withAdmins\', \'view\' => \'built-in-with-admins\']]" current="admin.payments.index" />');

        $this->assertStringContainsString('<a href="'.route('admin.payments.index').'" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab  id="tab-admin-payments-index"   aria-current="page" >All payments</a>', $html);
        $this->assertStringContainsString('<a href="'.route('admin.recoveryCases.index').'?standing=withAdmins&amp;view=built-in-with-admins" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab  id="tab-admin-recoveryCases-index"  >To recover</a>', $html);
    }

    public function test_tabs_flag_the_one_that_needs_attention(): void
    {
        $html = (string) $this->blade(
            '<x-tabs label="Sample area" :tabs="$tabs" :flags="$flags" current="admin.payments.index" />',
            [
                'tabs' => ['admin.payments.index' => 'All payments', 'admin.recoveryCases.index' => 'To recover', 'admin.invoices.index' => 'Invoices'],
                'flags' => ['admin.recoveryCases.index' => 'Over<due>', 'admin.invoices.index' => ''],
            ],
        );

        $this->assertStringContainsString('<nav class="mh-tabs" aria-label="Sample area"  id="tabStrip" data-mh-part >', $html);
        $this->assertStringContainsString('<a href="'.route('admin.payments.index').'" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab  id="tab-admin-payments-index"   aria-current="page" >All payments</a>', $html);
        $this->assertStringContainsString('<a href="'.route('admin.recoveryCases.index').'" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab  id="tab-admin-recoveryCases-index"  >To recover <span class="badge bg-danger-lt ms-1">Over&lt;due&gt;</span></a>', $html);
        $this->assertStringContainsString('<a href="'.route('admin.invoices.index').'" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab  id="tab-admin-invoices-index"  >Invoices</a>', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="page"'), 'Only the tab shown is marked.');
        $this->assertSame(1, substr_count($html, 'class="badge'), 'A tab with an empty flag draws no badge.');
    }

    public function test_tabs_mark_the_tab_of_the_route_of_the_request(): void
    {
        $request = Request::create(route('admin.recoveryCases.index'));
        $route = app('router')->getRoutes()->getByName('admin.recoveryCases.index');
        $this->assertInstanceOf(Route::class, $route);
        $request->setRouteResolver(static fn (): Route => $route);
        $this->app->instance('request', $request);

        $html = (string) $this->blade('<x-tabs label="Sample area" :tabs="[\'admin.payments.index\' => \'All payments\', \'admin.recoveryCases.index\' => \'To recover\']" />');

        $this->assertStringContainsString('<a href="'.route('admin.payments.index').'" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab  id="tab-admin-payments-index"  >All payments</a>', $html);
        $this->assertStringContainsString('<a href="'.route('admin.recoveryCases.index').'" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab  id="tab-admin-recoveryCases-index"   aria-current="page" >To recover</a>', $html);
    }

    public function test_the_component_page_shows_stepping_opened_from_a_list_and_back_alone_opened_another_way(): void
    {
        $html = (string) $this->get('/components/admin')->assertOk()->getContent();

        $this->assertSame(1, preg_match('#data-testid="sampleStepsFromList">(.*?)</nav>#s', $html, $found));
        $fromList = $found[1] ?? '';
        $this->assertSame(1, preg_match('#data-testid="sampleStepsBackAlone">(.*?)</nav>#s', $html, $found));
        $alone = $found[1] ?? '';
        $this->assertMatchesRegularExpression('#data-testid="back">.*?Back</span></a>.*?data-testid="previous">.*?<span class="btn btn-outline-secondary disabled" aria-disabled="true" title="Next result" data-testid="next">.*?data-testid="place">143 of 143</span>#s', $fromList);
        $this->assertStringContainsString('data-testid="back">', $alone);
        $this->assertStringNotContainsString('data-testid="previous"', $alone);
        $this->assertStringNotContainsString('data-testid="place"', $alone);
    }

    public function test_a_table_writes_each_cells_heading_so_a_phone_can_stack_it(): void
    {
        $view = $this->blade(<<<'BLADE'
            <x-table label="People" :headings="['Name', 'Plan', 'What can be done']" actions>
                @foreach ($people as $person)
                    <tr><td>{{ $person }}</td><td data-minor>First plan</td><td><a href="/x">Open</a></td></tr>
                @endforeach
            </x-table>
            BLADE, ['people' => ['Sample Person', 'A <b>bold</b> one']]);

        $html = (string) $view;
        $this->assertMatchesRegularExpression('#class="table table-vcenter mh-table card-table"\s+aria-label="People"#', $html);
        $this->assertStringContainsString('<th scope="col">Name</th>', $html);
        $this->assertStringContainsString('<th scope="col"><span class="visually-hidden">What can be done</span></th>', $html);
        $this->assertStringContainsString('<td data-label="Name">Sample Person</td><td data-minor="" data-label="Plan">First plan</td><td data-actions="">', $html);
        $this->assertStringContainsString('A &lt;b&gt;bold&lt;/b&gt; one', $html);
        $this->assertStringNotContainsString('mh-table-box', $html);
    }

    public function test_an_actions_column_given_no_heading_is_headed_actions_for_a_screen_reader(): void
    {
        $html = (string) $this->blade('<x-table label="Cases" :headings="[\'Payer\', \'\']" actions><tr><td>Sample Person</td><td><a href="/x">Open</a></td></tr></x-table>');

        $this->assertStringContainsString('<th scope="col"><span class="visually-hidden">Actions</span></th>', $html);
    }

    public function test_a_table_that_cannot_stack_scrolls_in_a_box_the_keyboard_reaches(): void
    {
        $html = (string) $this->blade('<x-table label="Roles against areas" :headings="[\'Role\', \'Room one\']" scroll><tr><th scope="row">Employee</th><td>Opens</td></tr></x-table>');

        $this->assertStringContainsString('<div class="mh-table-box" tabindex="0" role="region" aria-label="Roles against areas, which scrolls sideways on a narrow screen">', $html);
        $this->assertStringContainsString('mh-table--scroll', $html);
    }

    public function test_chips_are_links_that_name_the_parts_they_redraw_with_the_chosen_ones_marked(): void
    {
        $html = (string) $this->blade('<x-chips label="Show" target="showChips showList" :chips="[[\'label\' => \'Everything\', \'href\' => \'/events\', \'current\' => false], [\'label\' => \'Free\', \'href\' => \'/events?show=free\', \'current\' => true]]" />');

        $this->assertStringContainsString('<a class="mh-chip" href="/events" data-mh-target="showChips showList" >Everything</a>', $html);
        $this->assertStringContainsString('<a class="mh-chip" href="/events?show=free" data-mh-target="showChips showList"  aria-current="true" >Free</a>', $html);
    }

    public function test_a_calendar_with_nothing_on_says_so_and_still_shows_its_chips_and_month(): void
    {
        $view = $this->blade('<x-calendar :today="$today" :query="$query" page="/events" />', ['today' => self::today(), 'query' => new CalendarQuery]);

        $html = (string) $view;
        $view->assertSeeInOrder(['Upcoming', 'Everything', 'Classes', 'Free', 'Nothing is on the calendar yet.', self::today()->format('F Y')]);
        $this->assertStringContainsString('<a class="mh-chip" href="/events" data-mh-target="calendarWhole"  aria-current="true" >Everything</a>', $html);
        $this->assertStringContainsString('href="/events?show=classes"', $html);
        $this->assertStringContainsString('href="/events?show=noSignUp"', $html);
        $this->assertStringNotContainsString('Mine', $html);
        $this->assertStringNotContainsString('mh-views', $html);
        $this->assertStringNotContainsString('class="mh-event', $html);
        $this->assertMatchesRegularExpression('#class="mh-month__day mh-month__day--today"\s+aria-current="date"\s*>'.self::today()->format('j').'<#', $html);
        $this->assertStringContainsString('href="/events?month='.self::today()->modify('first day of next month')->format('Y-m').'"', $html);
    }

    public function test_a_calendar_filtered_to_nothing_offers_everything_again_and_its_chips_stand_in_order(): void
    {
        $category = str_repeat('c', 22);
        $query = new CalendarQuery(CalendarView::List, null, [CalendarShow::Free]);
        $view = $this->blade('<x-calendar :categories="$categories" :today="$today" :query="$query" page="/events" />', ['categories' => [['id' => $category, 'etag' => '"r632253728036ead2bc6b27a785511ec5"', 'name' => 'Sample category']], 'today' => self::today(), 'query' => $query]);

        $html = (string) $view;
        $view->assertSeeInOrder(['Everything', 'Classes', 'No sign-up needed', 'Free', 'Sample category', 'No results.', 'Show everything']);
        $this->assertStringContainsString('<a class="btn btn-outline-primary" href="/events" data-mh-target="calendarWhole">Show everything</a>', $html);
        $this->assertStringNotContainsString('Mine', $html);
        $this->assertStringNotContainsString('Ones I can take', $html);
        $this->assertMatchesRegularExpression('#<a class="mh-chip" href="/events" data-mh-target="calendarWhole"\s*>Everything</a>#', $html, 'Everything is not chosen while a filter is on.');
        $this->assertMatchesRegularExpression('#<a class="mh-chip" href="/events" data-mh-target="calendarWhole"\s+aria-current="true"\s*>Free</a>#', $html);
        $this->assertStringContainsString('href="/events?show=classes%2Cfree"', $html);
        $this->assertStringContainsString('href="/events?show=noSignUp%2Cfree"', $html);
        $this->assertStringContainsString('href="/events?show=free&amp;category='.$category.'"', $html);
    }

    public function test_a_calendar_draws_the_lines_it_is_given_and_filters_none_itself(): void
    {
        $query = new CalendarQuery(CalendarView::List, null, [CalendarShow::Free]);
        $html = (string) $this->blade('<x-calendar :events="$events" :today="$today" :query="$query" page="/events" />', ['events' => [self::event(1, 'A priced class')], 'today' => self::today(), 'query' => $query]);

        $this->assertStringContainsString('A priced class', $html, 'The server filtered; the calendar draws what it answered.');
        $this->assertStringNotContainsString('No results.', $html);
    }

    public function test_a_calendar_the_server_could_not_give_says_it_cannot_be_shown_and_never_that_nothing_is_on(): void
    {
        $html = (string) $this->blade('<x-calendar unavailable="Too many requests. Try again in a minute." :today="$today" :query="$query" page="/events" />', ['today' => self::today(), 'query' => new CalendarQuery(show: [CalendarShow::Free])]);
        $silent = (string) $this->blade('<x-calendar unavailable="" :today="$today" :query="$query" page="/events" />', ['today' => self::today(), 'query' => new CalendarQuery]);

        $this->assertStringContainsString('data-testid="calendarUnavailable"', $html);
        $this->assertStringContainsString('The calendar cannot be shown now. Too many requests. Try again in a minute.', $html);
        $this->assertStringContainsString('The calendar cannot be shown now. Try again in a minute.', $silent);
        foreach ([$html, $silent] as $page) {
            $this->assertStringNotContainsString('Nothing is on the calendar yet.', $page);
            $this->assertStringNotContainsString('No results.', $page);
        }
    }

    public function test_a_calendar_lists_its_events_by_day_marks_their_days_in_the_month_and_leads_on_to_the_next(): void
    {
        $first = self::today()->modify('+1 day');
        $events = [self::event(1, 'First class'), self::event(1, 'Second class'), self::event(3, 'Third class')];
        $more = ['href' => '/events?month=sample', 'label' => 'Show the next month'];
        $view = $this->blade('<x-calendar :events="$events" :more="$more" :today="$today" :query="$query" page="/events" id="cal" />', ['events' => $events, 'more' => $more, 'today' => self::today(), 'query' => new CalendarQuery]);

        $html = (string) $view;
        $view->assertSeeInOrder([$first->format('D'), 'Class', 'Moved', 'First class', '6:30 pm to 8:30 pm · Room one', '40.00 USD', 'members free', '5 seats left', 'Details', 'Second class', 'Third class', 'Show the next month']);
        $this->assertSame(2, substr_count($html, '<div class="mh-day" id="cal-day-'));
        $this->assertStringContainsString('<a class="mh-event" href="/events/1" data-mh-page>', $html);
        $this->assertStringContainsString('mh-seats mh-seats--few', $html);
        $this->assertStringContainsString('<span class="btn btn-sm btn-outline-secondary">Details</span>', $html);
        $this->assertStringContainsString('<p class="mh-calendar__more" data-testid="calendarMore"><a href="/events?month=sample" data-mh-target="calendarWhole">Show the next month</a></p>', $html);
        if ($first->format('Y-m') === self::today()->format('Y-m')) {
            $this->assertStringContainsString('href="#cal-day-'.$first->format('Y-m-d').'"', $html);
        }
    }

    public function test_a_class_of_several_meetings_is_marked_on_each_of_its_days_and_listed_once(): void
    {
        $first = self::today()->modify('first day of this month')->setTime(18, 30);
        $meets = [$first->format('Y-m-d'), $first->modify('+7 days')->format('Y-m-d'), $first->modify('+14 days')->format('Y-m-d')];
        $line = new CalendarEvent('/events/series', 'Class · 3 meetings', CalendarTone::Teaching, 'A class of three', $first, $first->modify('+2 hours'), 'Room one', null, CalendarSeats::Plenty, 'Free', null, 'Details', false, days: $meets);
        $list = (string) $this->blade('<x-calendar :events="$events" :today="$today" :query="$query" page="/events" />', ['events' => [$line], 'today' => self::today(), 'query' => new CalendarQuery]);
        $month = (string) $this->blade('<x-calendar :events="$events" :today="$today" :query="$query" page="/events" views />', ['events' => [$line], 'today' => self::today(), 'query' => new CalendarQuery(CalendarView::Month)]);

        $this->assertSame(1, substr_count($list, 'class="mh-event"'));
        foreach ($meets as $day) {
            $this->assertMatchesRegularExpression('#mh-month__day--on[^>]*>'.(int) substr($day, 8).'<#', $list);
        }
        $this->assertSame(3, substr_count($month, '<a class="mh-month__event" href="/events/series" data-mh-page>A class of three</a>'));
    }

    public function test_the_events_page_offers_list_month_and_week_and_draws_the_month_big(): void
    {
        $query = new CalendarQuery(CalendarView::Month);
        $view = $this->blade('<x-calendar :events="$events" :today="$today" :query="$query" page="/events" views />', ['events' => [self::event(0, 'A class today')], 'today' => self::today(), 'query' => $query]);

        $html = (string) $view;
        $this->assertStringContainsString('<a href="/events" data-mh-target="calendarWhole" >List</a>', $html);
        $this->assertStringContainsString('<a href="/events?view=month" data-mh-target="calendarWhole"  aria-current="true" >Month</a>', $html);
        $this->assertStringContainsString('<a href="/events?view=week" data-mh-target="calendarWhole" >Week</a>', $html);
        $this->assertStringContainsString('mh-month--big', $html);
        $this->assertStringContainsString('<a class="mh-month__event" href="/events/0" data-mh-page>A class today</a>', $html);
        $this->assertStringContainsString('mh-calendar__phone-only', $html);
        $this->assertStringNotContainsString('mh-calendar__month', $html);
    }

    public function test_the_week_draws_each_of_its_days_and_says_when_nothing_is_on(): void
    {
        $query = new CalendarQuery(CalendarView::Week);
        $html = (string) $this->blade('<x-calendar :events="$events" :today="$today" :query="$query" page="/events" views />', ['events' => [self::event(0, 'A class today')], 'today' => self::today(), 'query' => $query]);

        $this->assertSame(7, substr_count($html, '<div class="mh-day" id="calendar-day-'));
        $this->assertSame(6, substr_count($html, 'Nothing on.'));
    }

    public function test_the_page_says_its_width_with_a_word_and_the_layout_writes_the_class(): void
    {
        $full = (string) $this->blade('<x-layouts.page title="A list">Rows</x-layouts.page>');
        $reading = (string) $this->blade('<x-layouts.page title="A form" width="reading" area="admin">Fields</x-layouts.page>');

        $this->assertMatchesRegularExpression('#<div class="mh-page">\s*Rows#', $full);
        $this->assertStringContainsString('<body class="mh-area-public" data-mh-layout="', $full);
        $this->assertMatchesRegularExpression('#<div class="mh-page mh-page--reading">\s*Fields#', $reading);
        $this->assertStringContainsString('<body class="mh-area-admin" data-mh-layout="', $reading);
        $this->assertMatchesRegularExpression('#<script src="/assets/menu\.js\?v=\d+" defer></script>#', $full);
    }

    public function test_a_page_that_writes_a_measurement_for_its_width_is_refused(): void
    {
        $this->expectException(\Throwable::class);

        $this->blade('<x-layouts.page title="A form" width="44rem">Fields</x-layouts.page>')->assertSee('never');
    }

    public function test_the_header_holds_the_brand_the_menu_along_the_top_and_the_actions(): void
    {
        $view = $this->blade(<<<'BLADE'
            <x-layouts.page title="Home" area="member" site-name="Sample organization" home="/portal">
                <x-slot:menu><x-menu label="Your pages" testid="portalNavigation"><x-menu.entry href="/portal" label="Home" current /></x-menu></x-slot:menu>
                <x-slot:actions><x-account-menu name="Sample Person" /></x-slot:actions>
                The page
            </x-layouts.page>
            BLADE);

        $html = (string) $view;
        $view->assertSeeInOrder(['<header class="mh-header">', 'href="#menu" aria-label="Show the menu"', 'aria-label="Hide the menu"', 'data-testid="organizationName"', 'Sample organization', 'data-testid="portalNavigation"', 'mh-header__actions', 'accountMenu', '</header>', '<main id="main"', 'The page', 'sourceLink'], false);
        $this->assertStringNotContainsString('class="page"', $html);
    }

    public function test_the_admin_menu_stands_down_the_side_beside_the_page_and_no_menu_means_no_button(): void
    {
        $admin = (string) $this->blade("<x-layouts.page title=\"Home\" area=\"admin\">\n<x-slot:menu><x-menu variant=\"side\" label=\"Admin screens\" testid=\"adminNavigation\"><x-menu.entry href=\"/admin\" label=\"Home\" /></x-menu></x-slot:menu>\nThe page\n</x-layouts.page>");
        $bare = (string) $this->blade('<x-layouts.page title="Offline">The page</x-layouts.page>');

        $this->assertMatchesRegularExpression('#</header>\s*<div class="mh-shell__body">\s*<nav class="mh-menu mh-menu--side"#', $admin);
        $this->assertStringNotContainsString('mh-menu-button', $bare);
        $this->assertStringContainsString('<header class="mh-header">', $bare);
    }

    public function test_a_layout_that_draws_its_own_navigation_keeps_it(): void
    {
        $html = (string) $this->blade("<x-layouts.page title=\"Old\">\n<x-slot:navigation><aside data-testid=\"ownNavigation\">Menu</aside></x-slot:navigation>\nThe page\n</x-layouts.page>");

        $this->assertStringContainsString('data-testid="ownNavigation"', $html);
        $this->assertStringNotContainsString('mh-header', $html);
        $this->assertMatchesRegularExpression('#<div class="mh-page">\s*The page#', $html);
    }

    public function test_the_shared_layout_passes_the_width_on(): void
    {
        $html = (string) $this->blade('<x-layouts.face title="Confirm" :face="\App\Support\Admin\Face::Public" width="reading">Text</x-layouts.face>');

        $this->assertStringContainsString('Text', $html);
        $this->assertStringContainsString('data-testid="publicNavigation"', $html);
    }

    public function test_the_component_page_shows_each_part_of_the_kit_in_each_face(): void
    {
        foreach (['', '/portal', '/admin'] as $face) {
            $response = $this->get('/components'.$face)->assertOk();

            foreach (['componentLayouts', 'menus', 'grid', 'tiles', 'itemTiles', 'gallery', 'sampleGallery', 'split', 'emptyStates', 'tabs', 'areaTabs', 'steppingParts', 'sampleStepsFromList', 'sampleStepsBackAlone', 'stackingTable', 'scrollingTable', 'chips', 'calendars', 'sampleCalendar', 'emptyCalendar', 'filteredCalendar', 'sampleAccountMenu', 'sampleSwitchMember', 'dropdowns', 'sampleDropdown', 'sampleDropdownClosed'] as $testId) {
                $response->assertSee('data-testid="'.$testId.'"', false);
            }
            $response->assertSee('Nothing is on the calendar yet.');
            $response->assertSee('No results.');
        }
    }

    public function test_the_component_page_shows_the_kits_own_shell_in_each_area(): void
    {
        foreach (['public' => 'publicNavigation', 'member' => 'portalNavigation', 'admin' => 'adminNavigation'] as $area => $navigation) {
            $response = $this->get('/components/shell/'.$area)->assertOk();
            $html = (string) $response->getContent();

            $this->assertStringContainsString('<body class="mh-area-'.$area.'" data-mh-layout="', $html);
            $this->assertStringContainsString('data-testid="'.$navigation.'"', $html);
            $this->assertStringContainsString('<header class="mh-header">', $html);
            $this->assertStringContainsString('data-testid="sampleCalendar"', $html);
            if ($area === 'public') {
                $this->assertStringNotContainsString('data-testid="areaSwitch"', $html);
                $this->assertStringNotContainsString('data-testid="accountMenu"', $html);
            } else {
                $this->assertStringContainsString('data-testid="areaSwitch"', $html);
                $this->assertStringContainsString('data-testid="areaSwitchInMenu"', $html);
                $this->assertStringContainsString('data-testid="accountMenu"', $html);
            }
        }
        $this->assertMatchesRegularExpression('#<nav class="mh-menu mh-menu--side"#', (string) $this->get('/components/shell/admin')->getContent());
        $this->get('/components/shell/other')->assertNotFound();
    }

    public function test_where_the_organizations_currency_cannot_be_read_the_kits_pages_with_amounts_are_refused(): void
    {
        $this->app->instance(ApiTransport::class, (new ScriptedApi)->always('GET', '/api/v1/organization', 503, A::refusal('unavailable', 'Later.')));

        foreach (['/components', '/components/shell/public', '/components/sketches/visitorHome'] as $path) {
            $this->get($path)->assertStatus(503)->assertSee('data-testid="errorPage"', false)->assertDontSee('$40.00');
            $this->asANewRequest();
        }
    }

    public function test_the_kits_shell_page_does_not_exist_in_production(): void
    {
        $previous = (string) getenv('MH_ENVIRONMENT');
        putenv('MH_ENVIRONMENT=production');
        $_SERVER['MH_ENVIRONMENT'] = $_ENV['MH_ENVIRONMENT'] = 'production';
        try {
            $app = $this->createApplication();
            $response = $app->make(Kernel::class)->handle(Request::create('/components/shell/admin'));
        } finally {
            putenv('MH_ENVIRONMENT='.$previous);
            $_SERVER['MH_ENVIRONMENT'] = $_ENV['MH_ENVIRONMENT'] = $previous;
        }

        $this->assertSame(404, $response->getStatusCode());
    }
}
