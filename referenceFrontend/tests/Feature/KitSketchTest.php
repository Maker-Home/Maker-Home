<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Dom\HTMLDocument;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The parts of the kit the approved sketches need (resources/views/components): the shell's `lead` and
 * the headline block, the plain card, the soft button, the facts, the choices as rows, the event's panel
 * and the registration panel rebuilt on the kit's own classes; the badge's parts, the QR icon, the badge
 * button, the badge tile and the badge page's layout; and the five pages that draw the sketches whole
 * (/components/sketches/visitorHome, visitorPanel, memberPanel, memberHome, badge), with the component
 * page's part that shows each new part in each state.
 */
final class KitSketchTest extends TestCase
{
    private const string ORGANIZATION = '/api/v1/organization';

    private const array SKETCHES = ['visitorHome', 'visitorPanel', 'memberPanel'];

    private const array BADGE_SKETCHES = ['memberHome', 'badge'];

    private ScriptedApi $api;

    public function test_a_lead_is_drawn_first_in_the_main_region_flush_under_the_header(): void
    {
        $view = $this->blade(<<<'BLADE'
            <x-layouts.page title="Home">
                <x-slot:lead><x-hero eyebrow="Classes and events" title="A sample headline">A sample line.</x-hero></x-slot:lead>
                The page
            </x-layouts.page>
            BLADE);

        $view->assertSeeInOrder(['</header>', '<main id="main" class="mh-main mh-main--lead" tabindex="-1">', 'data-testid="hero"', '<div class="mh-page">', 'The page', '</main>'], false);
    }

    public function test_a_page_with_no_lead_is_drawn_as_it_always_was(): void
    {
        $html = (string) $this->blade('<x-layouts.page title="A list">Rows</x-layouts.page>');

        $this->assertStringContainsString('<main id="main" class="mh-main" tabindex="-1">', $html);
        $this->assertMatchesRegularExpression('#<main id="main" class="mh-main" tabindex="-1">\s*<div class="mh-page">\s*Rows#', $html);
        $this->assertStringNotContainsString('mh-main--lead', $html);
        $this->assertStringNotContainsString('mh-hero', $html);
    }

    public function test_the_public_and_the_members_layouts_pass_the_lead_on(): void
    {
        $public = (string) $this->blade("<x-layouts.public title=\"Home\">\n<x-slot:lead><x-hero title=\"A public headline\" /></x-slot:lead>\nThe page\n</x-layouts.public>");
        $bare = (string) $this->blade('<x-layouts.public title="Home">The page</x-layouts.public>');

        $this->assertMatchesRegularExpression('#class="mh-main mh-main--lead"[^>]*>\s*<section class="mh-hero"#', $public);
        $this->assertStringContainsString('A public headline', $public);
        $this->assertStringContainsString('<main id="main" class="mh-main" tabindex="-1">', $bare);
        $portal = (string) file_get_contents(resource_path('views/components/layouts/portal.blade.php'));
        $this->assertStringContainsString('<x-slot:lead>{{ $lead }}</x-slot:lead>', $portal, 'The member\'s layout passes the lead on as the public one does.');
    }

    public function test_the_headline_block_is_the_pages_one_h1_with_its_small_line_and_its_line_under_it(): void
    {
        $view = $this->blade('<x-hero eyebrow="Classes and events" title="A sample headline" id="theHero">A sample line.</x-hero>');

        $view->assertSeeInOrder(['<section class="mh-hero" aria-labelledby="theHero" data-testid="hero">', '<p class="mh-eyebrow">Classes and events</p>', '<h1 class="mh-hero__title" id="theHero">A sample headline</h1>', '<p class="mh-hero__sub">A sample line.</p>'], false);
        $bare = (string) $this->blade('<x-hero title="Only a headline" />');
        $this->assertStringContainsString('<h1 class="mh-hero__title" id="heroTitle">Only a headline</h1>', $bare);
        $this->assertStringNotContainsString('mh-eyebrow', $bare);
        $this->assertStringNotContainsString('mh-hero__sub', $bare);
    }

    public function test_a_plain_card_holds_its_title_in_its_body_and_a_row_of_small_buttons(): void
    {
        $view = $this->blade('<x-card plain title="Members pay less" id="plainCard" level="3" testid="plainCard"><p>A sentence.</p><x-slot:actions><a class="btn mh-btn--soft btn-sm" href="/a">A soft one</a></x-slot:actions></x-card>');

        $html = (string) $view;
        $view->assertSeeInOrder(['class="card mh-card mh-card--plain" aria-labelledby="plainCard"', 'data-testid="plainCard"', '<div class="card-body">', '<h3 class="mh-card__title" id="plainCard">Members pay less</h3>', '<p>A sentence.</p>', '<div class="mh-card__actions">', 'class="btn mh-btn--soft btn-sm"'], false);
        $this->assertStringNotContainsString('card-header', $html);
        $bare = (string) $this->blade('<x-card plain title="Yours" id="bareCard" href="/mine" more="All of them"><p>One.</p></x-card>');
        $this->assertStringNotContainsString('mh-card__actions', $bare);
        $this->assertMatchesRegularExpression('#<h2 class="mh-card__title" id="bareCard">Yours</h2>\s*<a class="mh-card__more" href="/mine">All of them#', $bare);
        $this->assertStringContainsString('<div class="card-header">', (string) $this->blade('<x-card title="A card" id="aCard"><p>One.</p></x-card>'), 'A card that is not plain keeps its head.');
    }

    public function test_the_facts_are_names_and_values_with_lines_and_one_drawn_amber(): void
    {
        $view = $this->blade('<x-facts testid="theFacts"><x-facts.fact label="When" :value="[\'A sample day\', \'10:00 am to 1:00 pm\']" /><x-facts.fact label="Seats" value="3 of 8 left" attention /></x-facts>');

        $html = (string) $view;
        $view->assertSeeInOrder(['<div class="mh-facts" data-testid="theFacts">', '<dl class="mh-facts__list">', '<dt class="mh-fact__label">When</dt>', '<span class="mh-fact__line">A sample day</span>', '<span class="mh-fact__line">10:00 am to 1:00 pm</span>', '<dt class="mh-fact__label">Seats</dt>', '<dd class="mh-fact__value mh-fact__value--attention">'], false);
        $this->assertSame(1, substr_count($html, 'mh-fact__value--attention'));
        $this->assertSame(2, substr_count($html, '<div class="mh-fact">'));
    }

    public function test_choices_stacked_are_real_radio_buttons_one_above_the_other_with_the_question_read_aloud(): void
    {
        $stacked = (string) $this->blade('<x-choices name="card" label="Pay with" stacked :choices="[\'saved\' => \'Card ending 4242\', \'another\' => \'Another card\']" value="saved" />');
        $side = (string) $this->blade('<x-choices name="card" label="Pay with" :choices="[\'saved\' => \'Card ending 4242\']" />');

        $this->assertStringContainsString('<fieldset class="mh-choices mh-choices--stacked">', $stacked);
        $this->assertStringContainsString('<legend class="visually-hidden">Pay with</legend>', $stacked);
        $this->assertMatchesRegularExpression('#<input type="radio" id="card-0" name="card" value="saved"\s+checked\s*>\s*<span>Card ending 4242</span>#', $stacked);
        $this->assertMatchesRegularExpression('#<input type="radio" id="card-1" name="card" value="another"\s*>\s*<span>Another card</span>#', $stacked);
        $this->assertStringContainsString('<fieldset class="mh-choices">', $side);
        $this->assertStringContainsString('<legend class="form-label">Pay with</legend>', $side);
    }

    public function test_the_event_panel_is_one_box_the_modal_takes_with_its_close_top_sides_and_foot(): void
    {
        $view = $this->blade(<<<'BLADE'
            <x-event-panel id="thePanel" testid="thePanel" title="Sample class" back="/events" mark="Sample category" jump-to="theRegisterMember">
                <p>The text.</p>
                <x-slot:marks><span class="badge">A second mark</span></x-slot:marks>
                <x-slot:facts><x-facts testid="theFacts"><x-facts.fact label="Where" value="Room one" /></x-facts></x-slot:facts>
                <x-slot:notice>One sentence of notice.</x-slot:notice>
                <x-slot:sides><p>The sides.</p></x-slot:sides>
                <x-slot:foot>The closing line.</x-slot:foot>
            </x-event-panel>
            BLADE);

        $view->assertSeeInOrder([
            '<section class="mh-event-panel" id="thePanel" data-mh-modal-body data-mh-modal-title="Sample class" data-mh-modal-title-id="thePanelTitle" aria-labelledby="thePanelTitle" data-testid="thePanel">',
            '<a class="mh-modal__close" href="/events" data-mh-modal-close aria-label="Close" data-testid="thePanelClose">',
            'icon-tabler-x',
            '<div class="mh-modal__event">',
            '<span class="badge bg-primary-lt">Sample category</span>',
            'A second mark',
            '<h1 class="mh-modal__heading" id="thePanelTitle">Sample class</h1>',
            '<div class="mh-modal__text"><p>The text.</p></div>',
            'data-testid="theFacts"',
            '<p class="mh-modal__notice" data-testid="thePanelNotice">One sentence of notice.</p>',
            '<a class="mh-modal__jump" href="#theRegisterMember" data-testid="thePanelJump">I am a member: sign in</a>',
            '<div class="mh-modal__sides"><p>The sides.</p></div>',
            '<div class="mh-modal__foot" data-testid="thePanelFoot">The closing line.</div>',
        ], false);
    }

    public function test_an_event_panel_draws_no_part_it_is_not_given(): void
    {
        $html = (string) $this->blade('<x-event-panel title="Sample class" back="/events" level="2" :tone="\App\Enums\CalendarTone::Open" mark="Drop-in" />');

        $this->assertStringContainsString('<h2 class="mh-modal__heading" id="eventPanelTitle">Sample class</h2>', $html);
        $this->assertStringContainsString('<span class="badge bg-success-lt">Drop-in</span>', $html);
        foreach (['mh-modal__text', 'mh-modal__notice', 'mh-modal__jump', 'mh-modal__sides', 'mh-modal__foot', 'mh-facts'] as $part) {
            $this->assertStringNotContainsString($part, $html);
        }
        $this->assertStringContainsString('data-mh-modal-close', $html);
    }

    public function test_the_registration_panel_stands_on_the_kits_own_classes_and_none_of_the_vendored_grid(): void
    {
        $html = (string) $this->blade('<x-register id="aPanel" label="Register" :signed-in="false"><x-slot:nonmember><p>The nonmember side</p></x-slot:nonmember><x-slot:member><p>The member side</p></x-slot:member></x-register>');

        $this->assertMatchesRegularExpression('#<div class="mh-register" id="aPanel" role="group" aria-label="Register" data-testid="register">\s*<p class="mh-register__jump">#', $html);
        $this->assertStringContainsString('<div class="mh-register__sides">', $html);
        $this->assertStringContainsString('<div class="mh-register__rule" data-testid="registerRule"><span class="mh-register__or">or</span></div>', $html);
        $this->assertDoesNotMatchRegularExpression('/class="[^"]*\b(row|g-0|col-[a-z0-9-]+|col|d-lg-[a-z-]+|d-none|p-3|px-3|pt-3|hr-text|vr)\b/', $html, 'No class of the vendored grid.');
    }

    public function test_a_registration_panel_inside_an_event_panel_leaves_its_own_jump_out(): void
    {
        $html = (string) $this->blade('<x-register id="aPanel" label="Register" :signed-in="false" :jump="false"><x-slot:nonmember><p>The nonmember side</p></x-slot:nonmember><x-slot:member><p>The member side</p></x-slot:member></x-register>');

        $this->assertStringNotContainsString('mh-register__jump', $html);
        $this->assertStringContainsString('data-testid="registerRule"', $html);
        $this->assertStringContainsString('id="aPanelMember"', $html);
    }

    public function test_a_sides_price_can_be_green_and_the_members_sign_in_is_the_soft_button_on_the_panel_alone(): void
    {
        $good = (string) $this->blade('<x-register.side id="aSide" title="I am a member" price="Free" price-note="for members" good><p>Inside</p></x-register.side>');
        $plain = (string) $this->blade('<x-register.side id="aSide" title="Not a member? Register here" price="$40"><p>Inside</p></x-register.side>');
        $panel = (string) $this->blade('<x-register.sign-in id="aSignIn" return-to="/events/a" />');
        $page = (string) $this->blade('<x-sign-in-form id="aForm" />');

        $this->assertMatchesRegularExpression('#<p class="mh-register__price mh-register__price--good" data-testid="price">\s*Free\s*<small>for members</small>#', $good);
        $this->assertStringContainsString('<p class="mh-register__price" data-testid="price">', $plain);
        $this->assertStringContainsString('<button type="submit" class="btn mh-btn--soft w-100">Sign in</button>', $panel);
        $this->assertStringContainsString('<div class="mh-register__after">', $panel);
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary w-100">Sign in</button>', $page, 'The sign-in page keeps the main button.');
    }

    public function test_the_footer_stands_past_a_rule_at_the_pages_width(): void
    {
        $html = (string) $this->blade('<x-source-footer />');

        $this->assertMatchesRegularExpression('#<footer class="footer footer-transparent d-print-none mh-footer">\s*<div class="mh-page mh-footer__in">#', $html);
        $this->assertStringContainsString('data-testid="sourceLink"', $html);
    }

    public function test_each_sketch_page_is_served_under_the_policy_with_nothing_inline_and_the_source_link(): void
    {
        foreach (self::SKETCHES as $sketch) {
            $response = $this->get('/components/sketches/'.$sketch)->assertOk();
            $html = (string) $response->getContent();

            $response->assertHeader('Content-Security-Policy', ContentSecurityHeaders::POLICY);
            $this->assertStringContainsString('href="https://source.mh.test/makerhome"', $html);
            $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
            $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
            $this->assertDoesNotMatchRegularExpression('/<style\b/i', $html, 'No style element.');
            $this->assertStringContainsString('<body class="mh-area-public" data-mh-layout="', $html);
            $this->assertSame(1, substr_count($html, '<h1'), $sketch.' has one h1.');
            $this->assertMatchesRegularExpression('#<a class="nav-link" href="[^"]*/components/sketches/visitorHome"\s+aria-current="page"\s*><span class="nav-link-title">Home</span></a>#', $html);
        }
        $this->get('/components/sketches/other')->assertNotFound();
    }

    public function test_the_visitors_home_leads_with_the_headline_then_the_calendar_and_the_plain_cards(): void
    {
        $html = (string) $this->get('/components/sketches/visitorHome')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<main id="main" class="mh-main mh-main--lead" tabindex="-1">\s*<section class="mh-hero"#', $html);
        $this->assertStringContainsString('<p class="mh-eyebrow">Classes and events</p>', $html);
        $this->assertStringContainsString('<a class="btn btn-primary" href="'.route('signIn.start').'" data-testid="signInLink">Sign in</a>', $html);
        $this->assertSeeInOrderIn($html, ['Upcoming', '>List</a>', '>Month</a>', '>Week</a>', 'Everything', 'Sample open evening', 'No sign-up needed', 'Class · 4 Wednesdays', 'Another sample class', '$220', 'members $160', 'Sample class', '3 seats left', 'A full sample class', 'Full', 'Join the waitlist', 'A sample evening', 'One more sample class', 'Needs a sample certification', 'mh-calendar__month', 'Members pay less', 'See membership', 'Hear about new classes', 'Tell me']);
        $this->assertStringContainsString('class="btn mh-btn--soft btn-sm"', $html);
        $this->assertStringContainsString('href="/components/sketches/visitorPanel"', $html);
        $this->assertStringContainsString('href="/components/sketches/memberPanel"', $html);
        $this->assertStringContainsString('<button type="button" class="btn btn-outline-primary btn-sm w-100">Tell me</button>', $html, 'The sample button sends nothing.');
    }

    public function test_the_panel_for_a_visitor_holds_the_facts_the_two_sides_and_the_closing_line(): void
    {
        $html = (string) $this->get('/components/sketches/visitorPanel')->assertOk()->getContent();
        $panel = self::part($html, 'sketchPanel');

        $this->assertStringContainsString('data-mh-modal-body="" data-mh-modal-title="Sample class" data-mh-modal-title-id="sketchPanelTitle"', $panel);
        $this->assertStringContainsString('<a class="mh-modal__close" href="/components/sketches/visitorHome" data-mh-modal-close="" aria-label="Close"', $panel);
        $this->assertSeeInOrderIn($panel, ['Sample category', '<h1 class="mh-modal__heading" id="sketchPanelTitle">Sample class</h1>', 'When', 'Location', 'Room one', 'Seats', 'mh-fact__value--attention', '3 of 8 left', 'You leave with', 'href="#sketchRegisterMember" data-testid="sketchPanelJump"', 'data-testid="sketchRegisterNonmember"', 'Not a member? Register here', 'No account is created.', '$40', 'Your name', 'Email address', 'Continue to payment', 'data-testid="sketchRegisterRule"', 'id="sketchRegisterMember"', 'I am a member', 'mh-register__price--good', 'Free', 'for members', 'Password', 'mh-btn--soft', 'Send me a sign-in link', 'Forgot your password?', 'data-testid="sketchPanelFoot"', 'Cancel up to two days before for a full refund.']);
        $this->assertSame(1, substr_count($panel, 'I am a member: sign in'), 'The panel draws the one jump, and the registration panel inside it none.');
        $this->assertMatchesRegularExpression('#<input type="hidden" name="returnTo" value="/components/sketches/visitorPanel">#', $panel);
        $this->assertStringContainsString('<button type="button" class="btn btn-primary w-100">Continue to payment</button>', $panel, 'The nonmember\'s sample button sends nothing.');
    }

    public function test_the_panel_for_a_member_holds_one_side_with_the_saved_card_and_another_as_rows(): void
    {
        $html = (string) $this->get('/components/sketches/memberPanel')->assertOk()->getContent();
        $panel = self::part($html, 'sketchMemberPanel');

        $this->assertStringContainsString('data-testid="accountMenu"', $html);
        $this->assertStringNotContainsString('data-testid="signInLink"', $html);
        $this->assertSeeInOrderIn($panel, ['Class · 4 Wednesdays', 'Another sample class', 'When', 'From ', 'Location', 'Room two', 'mh-register--one', 'Register', 'As Sample Person', '$160', 'member price', 'mh-choices--stacked', 'Card ending 4242', 'Another card', 'You have not signed Membership agreement yet.', 'Register and pay $160', 'Cancel up to two days before for a full refund.']);
        $this->assertSame(2, substr_count($panel, '<div class="mh-fact">'));
        foreach (['type="password"', 'mh-register__rule', 'mh-modal__jump', 'mh-modal__foot', 'Not a member? Register here'] as $absent) {
            $this->assertStringNotContainsString($absent, $panel);
        }
    }

    public function test_the_component_page_shows_each_new_part_in_each_state_and_links_the_sketches(): void
    {
        foreach (['/components', '/components/portal', '/components/admin', '/components/shell/member'] as $path) {
            $html = (string) $this->get($path)->assertOk()->getContent();

            foreach (['sketchParts', 'sketchPages', 'openVisitorPanel', 'openMemberPanel', 'sampleHero', 'samplePlainCard', 'samplePlainBare', 'sampleFacts', 'samplePanelTwo', 'samplePanelOne', 'samplePanelNone', 'samplePanelRegisterRule'] as $testId) {
                $this->assertStringContainsString('data-testid="'.$testId.'"', $html, $testId.' on '.$path);
            }
            foreach ([...self::SKETCHES, ...self::BADGE_SKETCHES] as $sketch) {
                $this->assertStringContainsString('href="'.route('kit.sketch', ['sketch' => $sketch]).'"', $html);
            }
            foreach (['sampleBadgeParts', 'sampleBadgeButton', 'sampleBadgeTile'] as $testId) {
                $this->assertStringContainsString('data-testid="'.$testId.'"', $html, $testId.' on '.$path);
            }
            $this->assertStringContainsString('<h3 class="mh-hero__title" id="sampleHeroTitle">A sample headline</h3>', $html, 'The sample block is no second h1.');
            $this->assertStringContainsString('<legend class="visually-hidden">Pay with</legend>', $html);
            $this->assertStringContainsString('No sign-up needed. Just come.', $html);
            $this->assertStringContainsString('<span class="badge bg-success-lt">You are registered</span>', $html);
        }
    }

    public function test_the_sketch_pages_do_not_exist_in_production(): void
    {
        $previous = (string) getenv('MH_ENVIRONMENT');
        putenv('MH_ENVIRONMENT=production');
        $_SERVER['MH_ENVIRONMENT'] = $_ENV['MH_ENVIRONMENT'] = 'production';
        try {
            $app = $this->createApplication();
            $response = $app->make(Kernel::class)->handle(Request::create('/components/sketches/visitorHome'));
        } finally {
            putenv('MH_ENVIRONMENT='.$previous);
            $_SERVER['MH_ENVIRONMENT'] = $_ENV['MH_ENVIRONMENT'] = $previous;
        }

        $this->assertSame(404, $response->getStatusCode());
    }

    public function test_a_person_signed_in_still_sees_the_visitors_panel_with_both_sides(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('personToken', 'renewal', time() + 600))->toArray()]);

        $panel = self::part((string) $this->get('/components/sketches/visitorPanel')->assertOk()->getContent(), 'sketchRegister');

        $this->assertStringContainsString('data-testid="sketchRegisterNonmember"', $panel);
        $this->assertStringContainsString('data-testid="sketchRegisterRule"', $panel);
    }

    public function test_the_badge_button_is_the_qr_icon_alone_read_aloud_as_show_my_membership_qr_code(): void
    {
        $html = (string) $this->blade('<x-badge-button href="/portal/badge" />');

        $this->assertMatchesRegularExpression('#^<a class="mh-badge-button" href="/portal/badge" aria-label="Show my membership QR code" data-testid="badgeButton"><svg aria-hidden="true" focusable="false"[^>]*icon-tabler-qrcode#', trim($html));
        $this->assertSame('', trim(strip_tags($html)), 'The button holds no words beside its label.');
    }

    public function test_the_badge_tile_is_one_link_with_the_qr_icon_and_its_two_lines(): void
    {
        $view = $this->blade('<x-badge-tile href="/portal/badge" />');

        $view->assertSeeInOrder(['<a class="mh-badge-tile" href="/portal/badge" data-testid="badgeTile">', '<span class="mh-badge-tile__icon">', 'icon-tabler-qrcode', '<span class="mh-badge-tile__title">Show my membership QR code</span>', '<span class="mh-badge-tile__line">Works with no signal.</span>', '</a>'], false);
        $this->assertSame(1, substr_count((string) $view, '<a '));
    }

    public function test_the_badge_pages_layout_has_no_menu_and_holds_the_name_close_the_panel_and_its_lines(): void
    {
        $html = (string) $this->blade('<x-layouts.badge title="Badge" close="/portal" home="/portal" site-name="Sample organization" name="Sample Person" turn="New code in 5 seconds"><span>The code</span></x-layouts.badge>');

        $this->assertSeeInOrderIn($html, [
            '<title>Badge · Sample organization</title>',
            '<header class="mh-header">',
            '<a class="mh-header__brand" href="/portal" id="siteBrand" data-mh-part data-testid="organizationName">',
            'Sample organization',
            '<a class="mh-badge-close" href="/portal" aria-label="Close" data-testid="badgeClose">',
            'icon-tabler-x',
            '</header>',
            '<div class="mh-badge" data-testid="badge">',
            '<div class="mh-badge__code" role="img" aria-label="Your membership QR code" data-testid="badgeCode">',
            '<div class="mh-badge__drawing" aria-hidden="true"><span>The code</span></div>',
            '<p class="mh-badge__turn" data-testid="badgeTurn">New code in 5 seconds</p>',
            '<h1 class="mh-badge__name" data-testid="badgeName">Sample Person</h1>',
            '<p class="mh-badge__foot">Works with no signal. Hold it up to the reader.</p>',
        ]);
        foreach (['mh-menu', 'mh-menu-button', 'Show the menu', 'accountMenu', 'membership is', 'Paid through', 'standing'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        $this->assertStringContainsString('<body class="mh-area-member" data-mh-layout="', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
    }

    public function test_the_member_home_sketch_puts_the_tile_first_and_the_button_before_the_account_menu(): void
    {
        $html = (string) $this->get('/components/sketches/memberHome')->assertOk()->getContent();
        $badge = route('kit.sketch', ['sketch' => 'badge'], false);

        $this->assertSeeInOrderIn($html, ['<header class="mh-header">', 'data-testid="portalNavigation"', '<a class="mh-badge-button" href="'.$badge.'" aria-label="Show my membership QR code" data-testid="badgeButton">', 'data-testid="accountMenu"', '</header>']);
        $this->assertSeeInOrderIn($html, ['data-testid="pageTitle"', 'class="mh-calendar__first"', '<a class="mh-badge-tile" href="'.$badge.'" data-testid="badgeTile">', '<section class="card mh-card mh-wide-only" aria-labelledby="sketchStandingTitle" data-testid="sketchStanding">', 'data-testid="sketchToFinish"', '<div class="mh-calendar__main">', 'class="mh-calendar__rest"', 'data-testid="sketchBalance"']);
        $this->assertStringContainsString('<body class="mh-area-member" data-mh-layout="', $html);
    }

    public function test_the_badge_sketch_holds_a_placeholder_in_its_panel_and_closes_to_the_member_home_sketch(): void
    {
        $html = (string) $this->get('/components/sketches/badge')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-testid="badgeCode">\s*<div class="mh-badge__drawing" aria-hidden="true"><svg aria-hidden="true" focusable="false"[^>]*icon-tabler-qrcode#', $html);
        $this->assertStringContainsString('<a class="mh-badge-close" href="'.route('kit.sketch', ['sketch' => 'memberHome'], false).'" aria-label="Close"', $html);
        $this->assertSeeInOrderIn($html, ['New code in 5 seconds', 'Sample Person', 'Works with no signal. Hold it up to the reader.']);
    }

    public function test_the_badge_sketches_are_served_under_the_policy_with_nothing_inline_and_the_source_link(): void
    {
        foreach (self::BADGE_SKETCHES as $sketch) {
            $response = $this->get('/components/sketches/'.$sketch)->assertOk();
            $html = (string) $response->getContent();

            $response->assertHeader('Content-Security-Policy', ContentSecurityHeaders::POLICY);
            $this->assertStringContainsString('href="https://source.mh.test/makerhome"', $html);
            $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
            $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
            $this->assertSame(1, substr_count($html, '<h1'), $sketch.' has one h1.');
        }
    }

    public function test_the_shell_of_the_member_and_the_admin_areas_holds_the_badge_button_and_the_public_shell_none(): void
    {
        foreach (['member', 'admin'] as $area) {
            $html = (string) $this->get('/components/shell/'.$area)->assertOk()->getContent();
            $this->assertSeeInOrderIn($html, ['<header class="mh-header">', 'data-testid="badgeButton"', 'data-testid="areaSwitch"', 'data-testid="accountMenu"', '</header>']);
        }
        $this->assertStringNotContainsString('data-testid="badgeButton"', (string) $this->get('/components/shell/public')->assertOk()->getContent());
    }

    public function test_the_stylesheet_shows_the_badge_button_and_tile_under_62rem_alone_and_a_wide_only_part_from_62rem_alone(): void
    {
        $sheet = (string) file_get_contents(public_path('assets/app.css'));

        $this->assertMatchesRegularExpression('#@media \(min-width: 62rem\) \{\s*\.mh-badge-button,\s*\.mh-badge-tile \{\s*display: none;\s*\}\s*\}#', $sheet);
        $this->assertMatchesRegularExpression('#@media \(width < 62rem\) \{\s*\.mh-wide-only \{\s*display: none;\s*\}\s*\}#', $sheet);
        $this->assertLessThan(strpos($sheet, '@media (min-width: 62rem) {'."\n".'    .mh-badge-button,'), strpos($sheet, '.mh-badge-tile {'), 'The rule that hides them comes after the rules that draw them.');
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new ScriptedApi;
        $this->api->always('GET', self::ORGANIZATION, 200, ['etag' => '"r0361513a7ba9a0ba2bec218efba567bc"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization']);
        $this->app->instance(ApiTransport::class, $this->api);
        Http::preventStrayRequests();
    }

    /**
     * Assert that the page holds each text, in order, as it is written in the markup.
     *
     * @param  string  $html  The page or part.
     * @param  list<string>  $texts  The texts, in the order they must stand.
     */
    private function assertSeeInOrderIn(string $html, array $texts): void
    {
        $from = 0;
        foreach ($texts as $text) {
            $at = strpos($html, $text, $from);
            $this->assertNotFalse($at, 'The page holds "'.$text.'" after what came before it.');
            $from = $at + strlen($text);
        }
    }

    /**
     * The element whose id is given, as the page draws it.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The element's id.
     */
    private static function part(string $html, string $id): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $element = $document->getElementById($id);
        self::assertNotNull($element, 'The part '.$id.' is drawn.');

        return $document->saveHtml($element);
    }
}
