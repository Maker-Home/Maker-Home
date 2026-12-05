<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\InPlace;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * Tabs that switch in place (<x-tabs>, <x-tab-panel>, public/assets/parts.js): the kit's page of tabs
 * (/components/tabs and /components/tabs/reading), each tab a page of its own whose strip and region a
 * tab redraws; a tab that leads out of the strip, which is a page; a second strip drawn inside the
 * region, which is no part; and the component page's samples, whose tabs all lead out.
 */
final class KitTabsTest extends TestCase
{
    private const string ORGANIZATION = '/api/v1/organization';

    /** The parts a tab names. */
    private const string TABS = 'tabHead tabStrip tabPanel';

    public function test_the_kits_tabs_are_pages_of_one_strip_that_redraw_the_strip_and_the_region_under_the_same_head(): void
    {
        $overview = (string) $this->get('/components/tabs')->assertOk()->getContent();
        $reading = (string) $this->get('/components/tabs/reading', InPlace::read(self::TABS))->assertOk()->getContent();

        foreach (['overview' => $overview, 'reading' => $reading] as $tab => $html) {
            $strip = InPlace::part($html, 'tabStrip');
            $this->assertSame(2, substr_count($strip, 'data-mh-target="'.self::TABS.'" data-mh-tab'), $tab.': Overview and Reading switch in place.');
            $this->assertStringContainsString('<a href="http://localhost/components" data-mh-page="">Components</a>', $strip, $tab.': a tab that leads out is a page.');
            $this->assertStringContainsString('<a class="opacity-50" aria-disabled="true" title="'.NoPermission::WORDS.'">Locked', $strip, $tab.': the tab the person may not open is drawn disabled.');
            $this->assertStringContainsString('>Reading <span class="badge bg-danger-lt ms-1">Overdue</span></a>', $strip, $tab.': the flag is drawn with the strip.');
            $this->assertStringNotContainsString('id="tabHead"', $html, $tab.': the head is the same on every tab, so it stays.');
            $this->assertLessThan(strpos($html, 'id="tabStrip"'), strpos($html, '<h1 class="page-title">Tabs</h1>'), $tab);
        }
        $this->assertMatchesRegularExpression('#<title>Tabs · #', $overview);
        $this->assertMatchesRegularExpression('#<title>Reading · #', $reading, 'Each tab\'s page has its own title, which the redraw takes.');
        $this->assertMatchesRegularExpression('#id="tab-kit-tabs-reading"\s+aria-current="page"\s*>Reading#', InPlace::part($reading, 'tabStrip'), 'The redrawn strip marks the tab shown, by an id the focus finds again.');
        $this->assertStringContainsString('data-testid="tabsOverview"', InPlace::part($overview, 'tabPanel'));
        $this->assertStringNotContainsString('data-testid="tabsOverview"', $reading);
    }

    public function test_a_tabbed_page_drawn_with_the_development_bar_marks_its_layout_on_the_body_where_no_script_changes_it(): void
    {
        $overview = (string) $this->get('/components/tabs')->assertOk()->getContent();
        $reading = (string) $this->get('/components/tabs/reading', InPlace::read(self::TABS))->assertOk()->getContent();

        foreach ([$overview, $reading] as $html) {
            $this->assertStringContainsString('<script src="/assets/devBar.js?v=', $html, 'The page is drawn as a developer\'s machine draws it, with the development bar, whose script adds a class to the body.');
            $this->assertMatchesRegularExpression('#<body class="mh-portal mh-area-member" data-mh-layout="member reading mh-portal">#', $html, 'The server marks the layout on the body, and the tab\'s answer carries the same mark, so the strip is taken in place.');
        }
        $writers = [];
        foreach (glob(public_path('assets').'/*.js') ?: [] as $script) {
            if (preg_match('/data-mh-layout[\'"]\s*,|dataset\.mhLayout\s*=/', (string) file_get_contents($script)) === 1) {
                $writers[] = basename($script);
            }
        }
        $this->assertSame([], $writers, 'No script writes the mark, so a script that changes the body (the development bar) never stops a tab from switching in place.');
        $this->assertStringContainsString("classList.add('mh-devbar-on')", (string) file_get_contents(public_path('assets/devBar.js')), 'The development bar still changes the body\'s classes, which the mark does not depend on.');
    }

    public function test_the_reading_tabs_region_says_when_its_page_was_read_and_no_tab_reads_itself_again(): void
    {
        $overview = (string) $this->get('/components/tabs')->assertOk()->getContent();
        $region = InPlace::part((string) $this->get('/components/tabs/reading', InPlace::read(self::TABS))->assertOk()->getContent(), 'tabPanel');

        $this->assertMatchesRegularExpression('#<div id="tabsClock" data-testid="tabsClock">\s*<p class="mb-0">Read at <span data-testid="tabsReadAt">#', $region, 'The region is drawn from the tab\'s own page.');
        $this->assertStringNotContainsString('data-mh-read-again', $region.$overview, 'No tab reads itself again.');
    }

    public function test_a_nested_strip_and_a_strip_of_pages_alone_are_no_part(): void
    {
        $nested = (string) $this->blade('<x-tabs label="Inner" nested :tabs="[\'admin.jobs\' => \'Schedule\', \'admin.jobs.runs\' => \'Runs\']" current="admin.jobs" />');
        $pages = (string) $this->blade('<x-tabs label="Out" :tabs="[\'admin.jobs\' => \'Schedule\']" :pages="[\'admin.jobs\']" />');

        $this->assertStringContainsString('<nav class="mh-tabs" aria-label="Inner" >', $nested, 'A second strip inside the region is redrawn with it.');
        $this->assertStringContainsString('<a href="'.route('admin.jobs.runs').'" data-mh-target="'.self::TABS.'" data-mh-tab  >Runs</a>', $nested, 'Its tabs still switch in place, with no id of their own.');
        $this->assertStringContainsString('<nav class="mh-tabs" aria-label="Out" >', $pages);
        $this->assertStringContainsString('<a href="'.route('admin.jobs').'" data-mh-page >Schedule</a>', $pages);
    }

    public function test_the_component_pages_sample_tabs_lead_out_as_pages_and_lead_to_the_kits_page_of_tabs(): void
    {
        $html = (string) $this->get('/components')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-mh-tab', $html, 'Each sample tab leads out of the component page.');
        $this->assertStringNotContainsString('id="tabStrip"', $html);
        $this->assertStringContainsString('<a href="http://localhost/components/tabs" data-testid="tabsInPlaceLink">', InPlace::part($html, 'tabPanel'));
    }

    public function test_the_kits_page_of_tabs_does_not_exist_in_production(): void
    {
        $previous = (string) getenv('MH_ENVIRONMENT');
        putenv('MH_ENVIRONMENT=production');
        $_SERVER['MH_ENVIRONMENT'] = $_ENV['MH_ENVIRONMENT'] = 'production';
        try {
            $app = $this->createApplication();
            $page = $app->make(Kernel::class)->handle(Request::create('/components/tabs'));
        } finally {
            putenv('MH_ENVIRONMENT='.$previous);
            $_SERVER['MH_ENVIRONMENT'] = $_ENV['MH_ENVIRONMENT'] = $previous;
        }

        $this->assertSame(404, $page->getStatusCode());
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $api = new ScriptedApi;
        $api->always('GET', self::ORGANIZATION, 200, ['etag' => '"r0ad7be31562d0d4d9d2f4f283d7852ee"', 'name' => 'Sample organization', 'timeZone' => 'America/Chicago', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization']);
        $this->app->instance(ApiTransport::class, $api);
        Http::preventStrayRequests();
    }
}
