<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Http\Controllers\Kit\ShowTourParts;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Support\Tours\Tour;
use App\Support\Tours\TourStep;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * A guided tour's parts (docs/design.md POR-21): a tour declared in PHP (App\Support\Tours) and drawn by
 * <x-tour> as a hidden list with the library and public/assets/tour.js; the "?" button that starts it
 * (<x-tour.start>), named Take the tour, and the offer of a tour on another page (<x-tour.offer>), both drawn hidden; the library committed
 * with its licence and integrity value; and the kit's page with the sample tour (/components/tour).
 */
final class KitTourTest extends TestCase
{
    private const string ORGANIZATION = '/api/v1/organization';

    private ScriptedApi $api;

    public function test_a_declared_tour_is_drawn_as_a_hidden_list_of_its_steps_with_the_library_and_the_script(): void
    {
        $tour = new Tour('sampleTour', 3, [
            new TourStep(null, 'Welcome <b>here</b>', 'A step in the middle & no target.'),
            new TourStep('sampleSave', 'Save', 'Press <i>Save</i>.'),
        ]);

        $html = (string) $this->blade('<x-tour :tour="$tour" />', ['tour' => $tour]);
        $auto = (string) $this->blade('<x-tour :tour="$tour" auto />', ['tour' => $tour]);

        $this->assertStringContainsString('<ol class="mh-tour" hidden data-mh-tour="sampleTour" data-mh-tour-version="3" data-mh-tour-taken="unknown" data-testid="tour">', $html);
        $this->assertStringContainsString('<ol class="mh-tour" hidden data-mh-tour="sampleTour" data-mh-tour-version="3" data-mh-tour-auto data-mh-tour-taken="unknown" data-testid="tour">', $auto);
        $this->assertStringContainsString('<li data-mh-tour-step><span data-mh-tour-title>Welcome &lt;b&gt;here&lt;/b&gt;</span> <span data-mh-tour-text>A step in the middle &amp; no target.</span></li>', $html, 'A step with no target names none, and its words are plain text.');
        $this->assertStringContainsString('<li data-mh-tour-step data-mh-tour-for="sampleSave"><span data-mh-tour-title>Save</span> <span data-mh-tour-text>Press &lt;i&gt;Save&lt;/i&gt;.</span></li>', $html);
        $this->assertSame(2, substr_count($html, '<li data-mh-tour-step'));
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/assets/vendor/driver\.js/driver\.css\?v=\d+">\s*<script src="/assets/vendor/driver\.js/driver\.js\.iife\.js\?v=\d+" defer></script>\s*<script src="/assets/tour\.js\?v=\d+" defer></script>#', $html, 'The library loads before the script, both from the frontend.');
    }

    public function test_the_question_mark_and_the_offer_are_drawn_hidden_and_the_offer_loads_the_script_alone(): void
    {
        $tour = ShowTourParts::tour();

        $start = (string) $this->blade('<x-tour.start />');
        $offer = (string) $this->blade('<x-tour.offer :tour="$tour" href="/elsewhere">First time here?</x-tour.offer>', ['tour' => $tour]);

        $this->assertSame('<button type="button" class="btn btn-icon mh-btn--soft mh-tour-help" data-mh-tour-start hidden aria-label="Take the tour" title="Take the tour" data-testid="tourStart">?</button>', trim($start), 'It reads "?", named Take the tour for a screen reader and on hover.');
        $this->assertStringContainsString('<div class="alert alert-info mh-tour-offer" role="status" hidden data-mh-tour-offer="kitSample" data-mh-tour-version="2" data-mh-tour-taken="unknown" data-testid="tourOffer">', $offer);
        $this->assertStringContainsString('<p class="mh-tour-offer__line">First time here?</p>', $offer);
        $this->assertStringContainsString('<a class="btn btn-primary" href="/elsewhere" data-testid="tourOfferTake">Take the tour</a>', $offer);
        $this->assertStringContainsString('<button type="button" class="btn mh-btn--soft" data-mh-tour-dismiss data-testid="tourOfferDismiss">Not now</button>', $offer);
        $this->assertMatchesRegularExpression('#<script src="/assets/tour\.js\?v=\d+" defer></script>#', $offer);
        $this->assertStringNotContainsString('driver.js', $offer, 'An offer never loads the library.');
    }

    public function test_a_tour_is_declared_with_a_name_a_version_and_at_least_one_step(): void
    {
        $refused = [];
        foreach ([
            static fn (): Tour => new Tour('Sample tour', 1, [new TourStep(null, 'A', 'B')]),
            static fn (): Tour => new Tour('sampleTour', 0, [new TourStep(null, 'A', 'B')]),
            static fn (): Tour => new Tour('sampleTour', 1, []),
            static fn (): Tour => new Tour('sampleTour', 1, [new TourStep('save button', 'A', 'B')]),
            static fn (): Tour => new Tour('sampleTour', 1, [new TourStep(null, ' ', 'B')]),
        ] as $declare) {
            try {
                $declare();
            } catch (\LogicException) {
                $refused[] = true;
            }
        }

        $this->assertCount(5, $refused);
        $this->assertSame(['kitSample', 2, 6], [ShowTourParts::tour()->name, ShowTourParts::tour()->version, count(ShowTourParts::tour()->steps)]);
    }

    public function test_the_kit_page_draws_the_sample_tour_over_targets_under_the_policy_with_nothing_inline(): void
    {
        $response = $this->get('/components/tour')->assertOk();
        $html = (string) $response->getContent();

        $response->assertHeader('Content-Security-Policy', ContentSecurityHeaders::POLICY);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
        $this->assertDoesNotMatchRegularExpression('/<style\b/i', $html, 'No style element.');
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('data-mh-tour-start hidden aria-label="Take the tour" title="Take the tour" data-testid="tourStart">?</button>', $html);
        $this->assertStringContainsString('data-mh-tour="kitSample" data-mh-tour-version="2" data-mh-tour-auto', $html);
        $this->assertSame(6, substr_count($html, '<li data-mh-tour-step'));
        foreach (['sampleName', 'sampleKept', 'sampleSave'] as $target) {
            $this->assertSame(1, substr_count($html, 'data-mh-tour-target="'.$target.'"'), $target);
            $this->assertStringContainsString('data-mh-tour-for="'.$target.'"', $html, $target);
        }
        $this->assertStringContainsString('data-mh-tour-for="sampleNotes"', $html);
        $this->assertStringNotContainsString('data-mh-tour-target="sampleNotes"', $html, 'One step names a target the page does not draw.');
        $this->assertStringContainsString('data-mh-tour-for="sampleReset"', $html);
        $this->assertStringContainsString('<button type="reset" class="btn" data-mh-tour-target="sampleReset" hidden>Reset</button>', $html, 'One step names a control drawn hidden.');
        $this->assertSame(1, substr_count($html, 'src="/assets/tour.js?v='), 'The script is loaded once.');
        $this->assertSame([], $this->api->callsBesideTheOrganization(), 'The tour calls nothing.');
    }

    public function test_the_component_page_leads_to_the_tour_and_offers_it(): void
    {
        foreach (['/components', '/components/portal', '/components/admin'] as $path) {
            $html = (string) $this->get($path)->assertOk()->getContent();

            $this->assertStringContainsString('data-testid="tourPartsLink"', $html, $path);
            $this->assertStringContainsString('hidden data-mh-tour-offer="kitSample" data-mh-tour-version="2"', $html, $path);
            $this->assertStringContainsString('href="'.route('kit.tour').'" data-testid="tourOfferTake"', $html, $path);
            $this->assertStringNotContainsString('driver.js', $html, $path);
        }
    }

    public function test_the_librarys_folder_holds_its_two_files_its_licence_and_what_it_is(): void
    {
        $folder = public_path('assets/vendor/driver.js');
        $files = array_values(array_diff(scandir($folder) ?: [], ['.', '..']));
        sort($files);

        $this->assertSame(['LICENSE', 'README.md', 'driver.css', 'driver.js.iife.js'], $files);
        $this->assertStringContainsString('The MIT License', (string) file_get_contents($folder.'/LICENSE'));
        $readme = (string) file_get_contents($folder.'/README.md');
        $this->assertStringContainsString('| Version | 1.14.0 |', $readme);
        $this->assertStringContainsString('sha512-BnCFuNU8QO2rrYiDra43Ortx6D6chqMvEMF1q3fWQfsC3xNyCX4T1P1vZDTXTxGdtcXh2v5r11hxSpNLF3DJVw==', $readme);
        $this->assertStringStartsWith('this.driver=this.driver||{},this.driver.js=(function(e){', (string) file_get_contents($folder.'/driver.js.iife.js'));
        $this->assertStringContainsString('.driver-popover{', (string) file_get_contents($folder.'/driver.css'));
    }

    public function test_the_tour_parts_do_not_exist_in_production(): void
    {
        $previous = (string) getenv('MH_ENVIRONMENT');
        putenv('MH_ENVIRONMENT=production');
        $_SERVER['MH_ENVIRONMENT'] = $_ENV['MH_ENVIRONMENT'] = 'production';
        try {
            $app = $this->createApplication();
            $page = $app->make(Kernel::class)->handle(Request::create('/components/tour'));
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
        $this->api = new ScriptedApi;
        $this->api->always('GET', self::ORGANIZATION, 200, ['etag' => '"rbc9e003a3d000f9cf73add6e187393ea"', 'name' => 'Sample organization', 'timeZone' => 'America/Chicago', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
        $this->app->instance(ApiTransport::class, $this->api);
        Http::preventStrayRequests();
    }
}
