<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Admin\Home\HomeShortcuts;
use App\Support\Ids;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ViewParts;
use Tests\TestCase;

/**
 * A press acts in place, and the check of it can be run again on every change (docs/codingStandards.md,
 * Pages; public/assets/parts.js). Every template is read as Blade reads it, its comments removed, and
 * each tag as it is written, so a kit part's properties are read where the view gives them:
 *
 * - Every POST form, and every confirm box (<x-confirm-action>), names the parts of its page its answer
 *   redraws (data-mh-target, a box's `target`) or is marked a page of its own (data-mh-page, a box's
 *   `page`). A form that holds a password, or that is marked data-mh-sign-out, data-mh-shown-once or
 *   data-mh-passkey, is a page by that mark. A form inside a modal's body (<x-modal-page>, or an element
 *   marked data-mh-modal-body, where a step marked data-mh-step stands) is the modal's, since the link
 *   that opens the modal names its parts; a form outside it is not, whatever the view draws besides.
 * - Every link marked data-mh-modal names the parts of the page under the modal, or is marked a page, and
 *   so does every `<x-button>` given `modal`, by its `target`. A
 *   kit part that draws such a link where it is given a target (MODAL_LINK_PARTS) is read where it is
 *   drawn, and a target it is given must be one the check can read. A part of PRESS_PARTS may name the
 *   target the page gives it on such a link too, as many as MODAL_LINKS_BY_PROPERTY says.
 * - A target is read as written, or as a constant of a class of the frontend written whole in the view
 *   (`{{ \App\…::NAME }}`, or `:target="\App\…::NAME"` on a kit part), whose value the check reads. Any
 *   other expression names no part the check can see, and is refused as no target.
 * - A form the page sends by itself when it has been idle (data-mh-idle-send) is sent as DELETE
 *   (`@method('DELETE')`), or is a GET written `method="get"` with no field at all and nothing written
 *   into its tag but its address and its seconds, which only goes to a page: nobody pressed it, so it may cancel, remove
 *   or go back, and never save, charge, sign or send anything of a person. The view alone cannot say
 *   what a route's action does, so the method is what the check reads.
 * - No form is itself a part: the script leaves a sent form that its answer did not replace switched
 *   off where it carries a key, and a form that is a part keeps its own element when it is redrawn.
 * - Every part a target names by its literal id, or by a constant of a class of the frontend, is drawn
 *   as a part in some view: an element with that id and data-mh-part, a card or a side of the
 *   registration panel given it as `part`, the list's bar, which is the part `listBar`, or the list's
 *   results (<x-list-bar.results>), the part `listResults`.
 * - No form that is a page by its secret names a target, so the script never sends it. A password field is a
 *   sign-in secret unless it is marked data-mh-device-secret: a secret a piece of hardware holds, such as a
 *   camera's password, which its own form sends in place as any field is.
 * - Every combobox (<x-combobox>) names its source as a route of the frontend, `:source="route('…')"`,
 *   whose address a POST reaches in the same controller, which its script sends as a person types
 *   (public/assets/combobox.js), so a write at the same address never takes its typing.
 *   A kit part that draws one from its property (SOURCE_BY_PROPERTY: a line of pills, the header's box and its bar)
 *   is read where it is drawn, by `:search` or `:action`; a view several routes draw names route() of
 *   the route that drew it, and every one of them (SOURCES_BY_NAME) is held so.
 * - No script but parts.js and modal.js reads an answer as a document or writes markup as text
 *   (DOMParser, innerHTML, outerHTML, insertAdjacentHTML, createContextualFragment).
 * - A tab switches in place: every tab link <x-tabs> draws names the parts its page redraws (the strip
 *   and the region its tabs switch) or is a page of its own, and every page that draws a strip of tabs,
 *   in its own view or in a view it includes, marks the region its tabs switch (<x-tab-panel>). A second
 *   strip marked `nested` stands inside that region in its own view.
 *
 * The box's own view draws the one form every box sends, declared by the box's properties where it is
 * drawn, so it is read there and not in its own file. A kit part whose presses take the target the page
 * gives the part (PRESS_PARTS: a box, or the forms of a discount code or of a donation line) is read in its own file like any
 * view, where those presses, as many as it names and nothing else, may name their target by the property
 * (TARGET_BY_PROPERTY), and where each place that draws it must give one the check can read.
 *
 * Every view and every script is held to each check, with no exemption. SECRET_SAMPLES names the kit's
 * samples of a form that is a page by its secret and still names a target, which the kit's page draws so
 * a walk in a browser can see the script leave it to the browser, with how many it draws.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class InPlaceDeclaredTest extends TestCase
{
    /** @var array<string, list<string>> The forms and boxes that register, pay, give money back or end a charge, by view, each by its test id. */
    private const array PAYING = [
        'resources/views/checkout/show.blade.php' => ['checkoutForm', 'checkoutRetryForm'],
        'resources/views/public/join/purchase.blade.php' => ['joinPayForm', 'joinFinishForm'],
        'resources/views/public/donate/show.blade.php' => ['donateForm'],
        'resources/views/public/donate/purchase.blade.php' => ['donationPayForm'],
        'resources/views/public/links/pay.blade.php' => ['payLinkForm'],
        'resources/views/public/sessions/memberSide.blade.php' => ['eventRegisterForm', 'eventCancel'],
        'resources/views/public/sessions/nonmemberSide.blade.php' => ['eventPurchaseForm', 'eventPurchasePay', 'eventPurchaseFinish'],
        'resources/views/public/sessions/waitlistButtons.blade.php' => ['eventTakeSeat'],
        'resources/views/public/registrations/show.blade.php' => ['manageCancel'],
    ];

    /** @var list<string> The views whose form or link is declared by the properties of the kit part each draws, read where the part is drawn. */
    private const array DRAWN_BY_PROPERTIES = ['resources/views/components/calendar/session.blade.php', 'resources/views/components/calendar/month.blade.php', 'resources/views/components/button.blade.php', 'resources/views/components/confirm-action.blade.php', 'resources/views/features/onboarding/onboarding/step.blade.php'];

    /** @var list<string> The kit parts whose combobox takes its source from a property, read where the part is drawn: a line of pills by its `search`, the header's box and its bar by their `action`. */
    private const array SOURCE_BY_PROPERTY = ['resources/views/components/pills-field.blade.php', 'resources/views/components/search-bar.blade.php', 'resources/views/components/search-box.blade.php'];

    /** @var array<string, list<string>> The views shared by several routes whose combobox names its source as route() of the route that drew it, with every route that draws each. */
    private const array SOURCES_BY_NAME = [
        'resources/views/search/page.blade.php' => ['admin.search', 'portal.search'],
        'resources/views/admin/picks/search.blade.php' => ['admin.picks.certifications', 'admin.picks.categories', 'admin.picks.agreements', 'admin.picks.places', 'admin.picks.mailingLists', 'admin.picks.roles', 'admin.picks.areas', 'admin.picks.globalAdmins', 'admin.picks.people', 'admin.picks.programInstructors'],
    ];

    /** @var list<string> The kit parts whose presses take the target the page gives the part, which is then read where the part is drawn. */
    private const array PRESS_PARTS = ['x-feature::billing.recurring', 'x-feature::billing.discount-code', 'x-feature::billing.donation-line', 'x-feature::accounting.posting-act', 'x-feature::accounting.posting-line'];

    /**
     * @var array<string, array{0: string, 1: string, 2: int}> The view of each part of PRESS_PARTS, with the tag each of its presses
     *                                                         opens with, how it names the target the page gives the part, as a
     *                                                         finding shows it, and how many such presses it draws; in the order the
     *                                                         views are read.
     */
    private const array TARGET_BY_PROPERTY = [
        'resources/views/features/accounting/posting-act.blade.php' => ['<form ', 'data-mh-target="…"', 2],
        'resources/views/features/accounting/posting-line.blade.php' => ['<x-feature::accounting.posting-act ', ':target="$target"', 1],
        'resources/views/features/billing/discount-code.blade.php' => ['<form ', 'data-mh-target="…"', 2],
        'resources/views/features/billing/donation-line.blade.php' => ['<form ', 'data-mh-target="…"', 3],
        'resources/views/features/billing/recurring.blade.php' => ['<x-confirm-action ', ':target="$target"', 1],
    ];

    /**
     * @var list<string> The kit parts that draw a link to a modal where they are given a target, which is then read where the part is drawn.
     */
    private const array MODAL_LINK_PARTS = ['x-feature::onboarding.onboarding.step'];

    /** @var array<string, int> The views of PRESS_PARTS that draw links to a modal naming the target the page gives the part, with how many. */
    private const array MODAL_LINKS_BY_PROPERTY = ['resources/views/features/billing/recurring.blade.php' => 1];

    /** @var list<string> The scripts that read an answer as a document. */
    private const array PARSERS = ['public/assets/parts.js', 'public/assets/modal.js'];

    /** What a script that reads markup or writes it as text calls. */
    private const string MARKUP_CALLS = '/\b(?:DOMParser|innerHTML|outerHTML|insertAdjacentHTML|createContextualFragment)\b/';

    /** @var array<string, int> The kit's samples of a form that is a page by its secret and names a target, by view, with how many. */
    private const array SECRET_SAMPLES = ['resources/views/kit/inPlace.blade.php' => 2];

    /** The view of the strip of tabs, whose links are read in their own file. */
    private const string TABS = 'resources/views/components/tabs.blade.php';

    /** @var list<string> The parts every tab link that switches in place names. */
    private const array TAB_PARTS = ['tabStrip', 'tabPanel'];

    /** What a Blade echo or a directive's arguments are read as: nothing of them is markup. */
    private const string BLANK = ViewParts::BLANK;

    /** A form's marks that make it a page of its own by the secret it holds or the answer it gives. */
    private const string SECRET_MARKS = '/\sdata-mh-(?:sign-out|shown-once|passkey)\b/';

    /** The mark of a form the page sends by itself once it has been idle (public/assets/parts.js). */
    private const string IDLE_SEND = '/\sdata-mh-idle-send(?=[\s>=])/';

    public function test_every_post_form_and_confirm_box_names_its_parts_or_is_a_page(): void
    {
        $found = [];
        $byProperty = [];
        foreach (array_diff_key($this->views(), array_flip(self::DRAWN_BY_PROPERTIES)) as $path => $source) {
            foreach (self::undeclaredPresses($source) as $press) {
                $byTarget = self::TARGET_BY_PROPERTY[$path] ?? null;
                if ($byTarget !== null && str_starts_with($press, $byTarget[0]) && str_contains($press, ' '.$byTarget[1])) {
                    $byProperty[$path] = ($byProperty[$path] ?? 0) + 1;
                } else {
                    $found[] = $path.': '.$press;
                }
            }
        }
        $this->assertSame(array_map(static fn (array $named): int => $named[2], self::TARGET_BY_PROPERTY), $byProperty, 'Each part of PRESS_PARTS draws its presses that take the target the page gives it, and no more.');

        $this->assertSame([], $found, 'Each of these is sent without naming the parts its answer redraws. Give it data-mh-target (a box its target) with the ids of the parts, or mark it data-mh-page where it is a page by the rules.');
    }

    public function test_every_link_to_a_modal_names_the_parts_under_it_or_is_a_page(): void
    {
        $found = [];
        $byProperty = [];
        foreach (array_diff_key($this->views(), array_flip(self::DRAWN_BY_PROPERTIES)) as $path => $source) {
            foreach (self::undeclaredModalLinks($source) as $link) {
                if (isset(self::MODAL_LINKS_BY_PROPERTY[$path]) && preg_match('/\s(?:data-mh-target="…"|:target="\$\w+")/', $link) === 1) {
                    $byProperty[$path] = ($byProperty[$path] ?? 0) + 1;
                } else {
                    $found[] = $path.': '.$link;
                }
            }
        }

        $this->assertSame(self::MODAL_LINKS_BY_PROPERTY, $byProperty, 'Each part of PRESS_PARTS draws its links to a modal that take the target the page gives it, and no more.');
        $this->assertSame([], $found, 'Each of these opens a modal without naming the parts of the page under it that a save redraws. Give it data-mh-target, or mark it data-mh-page.');
    }

    public function test_every_part_a_target_names_is_drawn_as_a_part(): void
    {
        $targets = [];
        $parts = [];
        foreach ($this->views() as $path => $source) {
            foreach (self::targetsNamed($source) as $id) {
                $targets[$id][] = $path;
            }
            $parts = [...$parts, ...self::partsDrawn($source)];
        }
        $missing = array_diff_key($targets, array_flip($parts));

        $this->assertArrayHasKey('inPlaceRoster', $targets, 'The kit\'s targets are read.');
        $this->assertSame([], array_map(static fn (array $paths): string => implode(', ', array_unique($paths)), $missing), 'These ids are named as targets and drawn as a part in no view.');
    }

    public function test_no_form_that_is_a_page_by_its_secret_names_a_target(): void
    {
        $found = [];
        $samples = [];
        foreach (array_diff_key($this->views(), array_flip(self::DRAWN_BY_PROPERTIES)) as $path => $source) {
            $secrets = self::secretsWithTargets($source);
            if (isset(self::SECRET_SAMPLES[$path])) {
                $samples[$path] = count($secrets);

                continue;
            }
            foreach ($secrets as $form) {
                $found[] = $path.': '.$form;
            }
        }

        $this->assertSame([], $found, 'A form that holds a sign-in secret, shows a secret once or signs out is a page of its own, and the script never sends it.');
        $this->assertSame(self::SECRET_SAMPLES, $samples, 'The kit draws its samples of such a form, and no more.');
    }

    public function test_every_form_that_registers_pays_cancels_or_stops_a_charge_is_a_page_and_names_no_part(): void
    {
        $views = $this->views();
        $found = [];
        foreach (self::PAYING as $path => $named) {
            $markup = self::markup($views[$path] ?? '');
            foreach ($named as $testid) {
                $tags = [
                    ...array_map(static fn (array $form): string => $form[0], self::forms($markup)),
                    ...self::tags($markup, 'x-confirm-action'),
                ];
                $tag = array_values(array_filter($tags, static fn (string $tag): bool => preg_match('/\s(?:data-)?testid="'.preg_quote($testid, '/').'"/', $tag) === 1))[0] ?? null;
                $page = $tag !== null && preg_match('/\s(?:data-mh-page|page)(?=[\s>\/=])/', $tag) === 1;
                if ($tag === null || ! $page || preg_match('/\s:?(?:data-mh-)?target=/', $tag) === 1) {
                    $found[] = $path.': '.$testid;
                }
            }
        }

        $this->assertSame([], $found, 'Each of these registers, pays, gives money back or ends a charge: it is a page of its own, sent once by the person\'s own press, and names no part.');
    }

    public function test_every_form_sent_when_the_page_is_idle_deletes_or_only_goes_back(): void
    {
        $found = [];
        $marked = 0;
        foreach ($this->views() as $path => $source) {
            $marked += preg_match_all(self::IDLE_SEND, self::markup($source));
            foreach (self::idleSendsThatDoNotDeleteOrGoBack($source) as $form) {
                $found[] = $path.': '.$form;
            }
        }

        $this->assertGreaterThan(0, $marked, 'The forms sent when the page is idle are read.');
        $this->assertSame([], $found, 'A form the page sends by itself when nobody is using it is sent as DELETE (@method(\'DELETE\')) or is a GET with no field, so it can only cancel, remove or go back, never save, charge or sign.');
    }

    public function test_the_check_finds_a_form_sent_when_idle_that_does_not_delete(): void
    {
        $deletes = <<<'BLADE'
            <form method="post" action="{{ $cancel }}" data-mh-page data-mh-idle-send="{{ $idleSeconds }}">@csrf @method('DELETE')<button type="submit">Cancel</button></form>
            <form method="post" action="/sign" data-mh-page>@csrf<button type="submit">Sign</button></form>
            <form method="get" action="{{ $back }}" data-mh-page data-mh-idle-send="60"><button type="submit">Back</button></form>
            BLADE;
        $saves = <<<'BLADE'
            {{-- @method('DELETE') --}}
            <form method="post" action="{{ $sign }}" data-mh-page data-mh-idle-send="60">@csrf @method('PATCH')<button type="submit">Sign</button></form>
            <form method="{{ $how }}" action="{{ $back }}" data-mh-page data-mh-idle-send="60"><button type="submit">Back</button></form>
            <form action="{{ $back }}" data-mh-page data-mh-idle-send="60"><button type="submit">Back</button></form>
            <form method="get" action="{{ $back }}" {{ $attributes }} data-mh-idle-send="60"><button type="submit">Back</button></form>
            <form method="get" action="{{ $back }}" data-mh-page data-mh-idle-send="60"><input type="hidden" name="name" value="{{ $name }}"><button type="submit">Back</button></form>
            <form method="get" action="{{ $back }}" data-mh-page data-mh-idle-send="60">@csrf<button type="submit">Back</button></form>
            BLADE;

        $this->assertSame([], self::idleSendsThatDoNotDeleteOrGoBack($deletes), 'A form sent when idle as DELETE or as a GET with no field passes, and a form not sent when idle is not read.');
        $this->assertCount(6, self::idleSendsThatDoNotDeleteOrGoBack($saves), 'A form sent when idle that is not a DELETE is found, a DELETE in a comment not counted, and so is a GET whose method is not written as get, whose tag carries more than its address, or that sends a field.');
    }

    public function test_no_form_is_itself_a_part(): void
    {
        $found = [];
        foreach ($this->views() as $path => $source) {
            foreach (self::forms(self::markup($source)) as [$tag]) {
                if (preg_match('/\sdata-mh-part(?=[\s>])/', $tag) === 1) {
                    $found[] = $path.': '.self::shown($tag);
                }
            }
        }

        $this->assertSame([], $found, 'A form that is a part keeps its element when it is redrawn, so a key it sent would stay on it: make the element around it the part.');
    }

    public function test_no_script_but_the_parts_and_the_modal_reads_an_answer_as_a_document(): void
    {
        $found = array_values(array_diff($this->parsingScripts(), self::PARSERS));

        $this->assertContains('public/assets/parts.js', $this->parsingScripts(), 'The scripts are read.');
        $this->assertSame([], $found, 'Only public/assets/parts.js and public/assets/modal.js take parts from an answer, and no script writes markup as text.');
    }

    public function test_every_combobox_asks_a_route_of_the_frontend_that_answers_post(): void
    {
        $routes = app('router')->getRoutes();
        $postsTo = static function (string $name) use ($routes): bool {
            $named = $routes->getByName($name);
            if ($named === null) {
                return false;
            }
            try {
                $matched = $routes->match(Request::create('/'.preg_replace('/\{[^}]+\}/', str_repeat('a', Ids::LENGTH), $named->uri()), 'POST'));
            } catch (HttpException) {
                return false;
            }

            return $matched->getActionName() === $named->getActionName();
        };
        $found = [];
        $looked = 0;
        foreach ($this->views() as $path => $source) {
            $markup = self::markup($source);
            $named = self::SOURCES_BY_NAME[$path] ?? null;
            foreach ([...self::tags($markup, 'x-combobox'), ...self::tags($markup, 'x-pills-field'), ...self::tags($markup, 'x-search-box'), ...self::tags($markup, 'x-search-bar')] as $tag) {
                if (str_starts_with($tag, '<x-pills-field') || str_starts_with($tag, '<x-search-box') || str_starts_with($tag, '<x-search-bar')) {
                    $property = str_starts_with($tag, '<x-pills-field') ? 'search' : 'action';
                } elseif (in_array($path, self::SOURCE_BY_PROPERTY, true)) {
                    continue;
                } else {
                    $property = 'source';
                }
                $looked++;
                $names = $named !== null && $property === 'source' && preg_match('/\s:source="route\(\s*\$/', $tag) === 1
                    ? $named
                    : (preg_match('/\s:'.$property.'="route\(\s*\'([\w.]+)\'/', $tag, $one) === 1 ? [$one[1]] : []);
                $answers = array_filter($names, $postsTo);
                if ($names === [] || count($answers) !== count($names)) {
                    $found[] = $path.': '.self::shown($tag);
                }
            }
        }

        $this->assertGreaterThan(0, $looked, 'The comboboxes are read.');
        $this->assertSame([], $found, 'Each of these names no source its script can ask. Name it as route(\'…\'), a route of the frontend whose address answers POST with the same controller as GET, shadowed by no other route.');
    }

    public function test_every_tab_link_names_the_strip_and_its_region_or_is_a_page(): void
    {
        $links = array_values(array_filter(self::tags(self::markup($this->views()[self::TABS] ?? ''), 'a'), static fn (string $tag): bool => str_contains($tag, ' href=')));
        $found = [];
        foreach ($links as $link) {
            preg_match('/\sdata-mh-target="([^"]*)"/', $link, $named);
            $names = preg_split('/\s+/', trim($named[1] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $inPlace = array_diff(self::TAB_PARTS, $names) === [] && preg_match('/\sdata-mh-tab(?=[\s>])/', $link) === 1;
            if (! $inPlace && preg_match('/\sdata-mh-page(?=[\s>])/', $link) !== 1) {
                $found[] = self::shown($link);
            }
        }

        $this->assertCount(2, $links, 'The strip draws a link for a tab that switches in place and one for a tab that is a page.');
        $this->assertSame([], $found, 'Each tab link names the strip and the region its tabs switch, or is marked a page.');
    }

    public function test_every_page_that_draws_tabs_marks_the_region_they_switch(): void
    {
        $views = $this->views();

        $this->assertNotSame([], array_filter($views, static fn (string $source): bool => str_contains($source, '<x-tab-panel')), 'The regions are read.');
        $this->assertSame([], self::tabsWithoutPanel($views), 'Each of these draws a strip of tabs without the region its tabs switch: mark it with <x-tab-panel>, from under the strip to the end of the page, and draw a second strip inside it as `nested`.');
    }

    /**
     * A link a view draws to a page of the frontend that is a modal's form opens it as a modal. A page is
     * a modal's form where a view its route's controller draws, or one that view includes, holds the body
     * the modal takes (<x-modal-page>, or an element marked data-mh-modal-body). A link names its page by
     * `route('…')` in its address; one whose address is a value made elsewhere names no page the check can
     * read. The layouts and the kit's parts are left out, since they draw no link inside a page's main part.
     * A shortcut of the admin's home to such a page opens it in a modal too.
     */
    public function test_every_link_to_a_modal_form_opens_it_as_a_modal(): void
    {
        $views = $this->views();
        $modalBody = '/<x-modal-page(?=[\s>\/])|\sdata-mh-modal-body(?=[\s>=])/';
        $file = static fn (string $name): string => 'resources/views/'.str_replace('.', '/', $name).'.blade.php';
        $holdsBody = static function (string $path, array $seen = []) use (&$holdsBody, $views, $file, $modalBody): bool {
            if (isset($seen[$path]) || ! isset($views[$path])) {
                return false;
            }
            $seen[$path] = true;
            $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $views[$path]);
            if (preg_match($modalBody, $source) === 1) {
                return true;
            }
            preg_match_all('/@include(?:If|When)?\(\s*(?:[^,]+,\s*)?\'([\w.\/-]+)\'/', $source, $named);
            foreach ($named[1] as $included) {
                if ($holdsBody($file($included), $seen)) {
                    return true;
                }
            }

            return false;
        };
        $modalRoutes = [];
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            $controller = explode('@', $route->getActionName())[0];
            if ($route->getName() === null || ! in_array('GET', $route->methods(), true) || ! class_exists($controller)) {
                continue;
            }
            $source = (string) file_get_contents((string) (new \ReflectionClass($controller))->getFileName());
            preg_match_all('/->(?!route\()\w+\(\s*\'([\w]+(?:\.[\w]+)+)\'\s*[,)]/', $source, $made);
            foreach ($made[1] as $view) {
                if ($holdsBody($file($view))) {
                    $modalRoutes[$route->getName()] = true;
                }
            }
        }
        $found = [];
        foreach ($views as $path => $source) {
            if (str_starts_with($path, 'resources/views/components/') || str_starts_with($path, 'resources/views/features/')) {
                continue;
            }
            $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
            preg_match_all('/<a(?=\s)(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', $source, $links);
            foreach ($links[0] as $link) {
                if (preg_match('/\shref="\{\{\s*route\(\'([\w.]+)\'/', $link, $named) === 1 && isset($modalRoutes[$named[1]])
                    && preg_match('/\sdata-mh-modal(?=[\s>])/', $link) !== 1) {
                    $found[] = $path.': '.self::shown($link);
                }
            }
        }

        foreach ($this->app->make(HomeShortcuts::class)->all() as $shortcut) {
            if (isset($modalRoutes[$shortcut->routeName]) && ! $shortcut->modal) {
                $found[] = 'the home\'s shortcut '.$shortcut->label;
            }
        }

        $this->assertArrayHasKey('admin.sessions.changeRequests.decline', $modalRoutes, 'The pages that are a modal\'s form are read.');
        $this->assertSame([], $found, 'Each of these leads by a plain link to a page that is a modal\'s form, so the whole page loads: mark it data-mh-modal with the parts a save redraws.');
    }

    public function test_the_check_finds_a_page_of_tabs_with_no_region_and_a_nested_strip_outside_one(): void
    {
        $views = [
            'resources/views/a/page.blade.php' => "<x-layouts.admin title=\"A\">\n    @include('a.head')\n    <p>No region.</p>\n</x-layouts.admin>",
            'resources/views/a/head.blade.php' => '<x-tabs label="A" :tabs="$tabs" />',
            'resources/views/b/page.blade.php' => "<x-layouts.admin title=\"B\">\n    @include('a.head')\n    <x-tab-panel><x-tabs label=\"Inner\" nested :tabs=\"\$tabs\" /></x-tab-panel>\n</x-layouts.admin>",
            'resources/views/c/page.blade.php' => "<x-layouts.admin title=\"C\">\n    <x-tabs label=\"C\" :tabs=\"\$tabs\" />\n    <x-tabs label=\"Inner\" nested :tabs=\"\$tabs\" />\n    <x-tab-panel><p>Shown.</p></x-tab-panel>\n</x-layouts.admin>",
        ];

        $this->assertSame(['resources/views/a/page.blade.php', 'resources/views/c/page.blade.php: <x-tabs label="Inner" nested :tabs="$tabs" />'], self::tabsWithoutPanel($views));
    }

    /**
     * A link back to its own page redraws in place. Each page is the view its route's controller makes,
     * with each view it includes. A link in it leads back to that page where its address is the page's
     * own route with no parameter of the path, or with a field of the query besides them (a filter, a
     * cursor, the fields it spreads), or is the address of the request itself. Such a link names the
     * parts it redraws (data-mh-target), or closes a modal or a box (data-mh-modal-close), or is a tab
     * (data-mh-tab). The kit's filters that are links (<x-chips>) and its pager (<x-pager>) always
     * lead back to their page, so every use of either is given the parts it redraws, wherever it is
     * drawn. A link to another record of the same route, by the parameters of its path alone, leads to
     * another page, and so does a route given by an expression the check cannot read.
     */
    public function test_every_link_back_to_its_own_page_names_its_parts_or_closes_a_box_or_is_a_tab(): void
    {
        $views = $this->views();
        $clean = static fn (string $source): string => (string) preg_replace(['/\{\{--.*?--\}\}/s', '/@php\b(?!\s*\().*?@endphp/s'], '', $source);
        $pages = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $class = $route->getControllerClass();
            if ($route->getName() === null || ! in_array('GET', $route->methods(), true) || ! is_string($class) || ! class_exists($class)) {
                continue;
            }
            preg_match_all('/->make\(\s*\'([\w.]+)\'/', (string) file_get_contents((string) (new \ReflectionClass($class))->getFileName()), $made);
            $queue = $made[1];
            $seen = [];
            while ($queue !== []) {
                $path = 'resources/views/'.str_replace('.', '/', (string) array_shift($queue)).'.blade.php';
                if (isset($seen[$path]) || ! isset($views[$path])) {
                    continue;
                }
                $seen[$path] = true;
                $pages[$path][$route->getName()] = $route->parameterNames();
                preg_match_all('/@include\w*\((?:[^()\']|\([^()]*\))*?\'([\w.]+)\'/', $clean($views[$path]), $included);
                $queue = [...$queue, ...$included[1]];
            }
        }
        $own = static function (string $url, array $routes): bool {
            if (preg_match('/\brequest\(\)->(?:url|fullUrl\w*)\(|\burl\(\)->(?:current|full)\(/', $url) === 1) {
                return true;
            }
            if (preg_match('/^route\(\s*\'([\w.]+)\'\s*(?:,(.*))?\)\s*(?:\.\s*\'[^\']*\')?(?:#[\w-]*)?$/s', trim($url), $call) !== 1 || ! isset($routes[$call[1]])) {
                return false;
            }
            preg_match_all('/\'(\w+)\'\s*=>/', $call[2] ?? '', $keys);

            return $routes[$call[1]] === [] || str_contains($call[2] ?? '', '...') || array_diff($keys[1], $routes[$call[1]]) !== [];
        };
        $declared = static fn (string $tag, string $attribute): bool => preg_match('/\s:'.$attribute.'="[^"]*\S[^"]*"/', $tag) === 1
            || (preg_match('/\s'.$attribute.'="([^"]*)"/', $tag, $named) === 1 && trim(str_replace(self::BLANK, 'x', $named[1])) !== '');
        $found = [];
        $looked = 0;
        foreach ($views as $path => $source) {
            $echoes = [];
            $markup = (string) preg_replace_callback('/\{\{(.*?)\}\}/s', static function (array $echo) use (&$echoes): string {
                $echoes[] = trim($echo[1]);

                return "\u{2}".(count($echoes) - 1)."\u{3}";
            }, $clean($source));
            $markup = (string) preg_replace('/(@\w+)\s*(\((?:[^()]++|(?2))*\))/', '$1('.self::BLANK.')', $markup);
            foreach (self::tags($markup, 'a') as $tag) {
                if (! isset($pages[$path]) || preg_match('/\shref="([^"]*)"/', $tag, $href) !== 1) {
                    continue;
                }
                $url = (string) preg_replace_callback('/\x{2}(\d+)\x{3}/u', static fn (array $at): string => $echoes[(int) $at[1]], $href[1]);
                if (! $own($url, $pages[$path])) {
                    continue;
                }
                $looked++;
                if (! $declared($tag, 'data-mh-target') && preg_match('/\sdata-mh-(?:modal-close|tab)(?=[\s>])/', $tag) !== 1) {
                    $found[] = $path.': '.self::shown($url);
                }
            }
            foreach (['x-chips', 'x-pager'] as $part) {
                foreach (self::tags($markup, $part) as $tag) {
                    $looked++;
                    if (! $declared($tag, 'target')) {
                        $found[] = $path.': '.self::shown((string) preg_replace('/\x{2}\d+\x{3}/u', self::BLANK, $tag));
                    }
                }
            }
        }

        $this->assertSame(['admin.audit' => []], array_intersect_key($pages['resources/views/admin/audit/index.blade.php'] ?? [], ['admin.audit' => true]), 'The pages are read from their routes.');
        $this->assertTrue($own("route('admin.audit', ['requestId' => \$entry->requestId])", ['admin.audit' => []]) && ! $own("route('admin.places.show', ['placeId' => \$one->id])", ['admin.places.show' => ['placeId']]), 'A filter leads back to its page, and another record of its route does not.');
        $this->assertGreaterThan(50, $looked, 'The links back to their own page are read.');
        $this->assertSame([], $found, 'Each of these leads back to its own page and loads it whole. Give it data-mh-target with the parts it redraws, the part that holds it among them, or data-mh-modal-close where it closes a modal or a box.');
    }

    public function test_the_check_finds_a_press_and_a_link_that_name_nothing_and_passes_those_declared(): void
    {
        $undeclared = <<<'BLADE'
            {{-- <form method="post" action="/in/a/comment"></form> --}}
            <form method="post" action="{{ $row->checkIn }}">@csrf<button type="submit">Check in</button></form>
            <x-confirm-action id="end" label="End" title="End it?" confirm="End it" :action="$end"><p>Sure?</p></x-confirm-action>
            <a href="{{ $edit }}" data-mh-modal>Edit</a>
            <section data-mh-modal-body><form method="post" action="/in/the/body" data-mh-step>@csrf</form></section>
            <form method="post" action="/after/the/body" data-mh-step>@csrf</form>
            <form method="post" action="/dynamic" data-mh-target="{{ $parts }}">@csrf</form>
            <x-confirm-action id="end" label="End" title="End it?" confirm="End it" :action="$end" :target="$parts"><p>Sure?</p></x-confirm-action>
            <x-feature::onboarding.onboarding.step id="step" mark="toDo" title="Step" action="Do it" :href="$form" :target="$parts" />
            <x-feature::billing.recurring from="store" />
            <x-button :href="$edit" modal>Edit</x-button>
            BLADE;
        $declared = <<<'BLADE'
            <form method="post" action="{{ $row->checkIn }}" @if ($row->late) class="late" @endif data-mh-target="cardRoster cardFacts">@csrf</form>
            <form method="post" action="/checkout" data-mh-page>@csrf</form>
            <form method="post" action="/sign-out" data-mh-sign-out>@csrf</form>
            <form method="post" action="/password"><input type="password" name="password"></form>
            <form method="get" action="/list"><input name="search"></form>
            <section data-mh-modal-body><div><form method="post" action="/guests" data-mh-step>@csrf</form></div></section>
            <x-confirm-action id="end" label="End" title="End it?" confirm="End it" :action="$end" target="cardFoot"><p>Sure?</p></x-confirm-action>
            <x-confirm-action id="out" label="Sign out" title="Sign out?" confirm="Sign out" :action="$out" sign-out><p>Sure?</p></x-confirm-action>
            <a href="{{ $edit }}" data-mh-modal data-mh-target="cardFacts">Edit</a>
            <a href="{{ $panel }}" data-mh-modal data-mh-page>Open</a>
            <x-modal-page title="Edit" :back="$back" :action="$save" save="Save"><input name="name"></x-modal-page>
            <x-feature::onboarding.onboarding.step id="step" mark="toDo" title="Step" action="Do it" :href="$form" target="cardFacts" />
            <x-feature::onboarding.onboarding.step id="other" mark="toDo" title="Other" action="Open it" :href="$page" />
            <x-feature::billing.recurring from="store" target="recurringList" />
            <x-button :href="$edit" modal target="cardFacts">Edit</x-button>
            <x-button :href="$page">Open</x-button>
            BLADE;

        $this->assertCount(6, self::undeclaredPresses($undeclared), 'A form with no target, a box with none, a step outside a modal\'s body, a target the check cannot read, and a part of boxes given none.');
        $this->assertCount(3, self::undeclaredModalLinks($undeclared), 'A link with no target, a kit part given a target the check cannot read, and a button to a modal with no target.');
        $this->assertSame([], self::undeclaredPresses($declared), 'A target, a page, a secret, a GET and a modal\'s page are each declared.');
        $this->assertSame([], self::undeclaredModalLinks($declared));
    }

    public function test_the_check_reads_the_targets_and_the_parts_and_finds_a_secret_with_a_target(): void
    {
        $source = <<<'BLADE'
            <form method="post" action="/x" data-mh-target="{{ \App\Http\Controllers\Kit\ShowInPlaceParts::ROSTER }}">@csrf</form>
            <x-pager :first="$first" :next="$next" :target="\App\Http\Controllers\Kit\ShowInPlaceParts::LIST" />
            <div id="inPlaceRoster" data-mh-part></div>
            <x-card title="Note" id="noteTitle" part="inPlaceNote">A note.</x-card>
            <x-list-bar :bar="$bar" label="People" />
            <x-list-bar.results><p>None.</p></x-list-bar.results>
            <form method="post" action="/sign-out" data-mh-sign-out data-mh-target="cardRoster">@csrf</form>
            BLADE;

        $this->assertSame(['inPlaceRoster', 'inPlaceCount', 'listBar', 'listResults', 'cardRoster'], self::targetsNamed($source));
        $this->assertSame(['inPlaceRoster', 'inPlaceNote', 'listBar', 'listResults'], self::partsDrawn($source));
        $this->assertSame(['tabHead'], self::partsDrawn('<x-page-header part="tabHead" title="Roles" />'), 'A page\'s header given a part is a part.');
        $this->assertCount(1, self::secretsWithTargets($source));
    }

    /**
     * Whether a tag names a target the check can read: written as text, or as a constant read for it.
     *
     * @param  string  $tag  The tag, as markup reads it.
     * @param  string  $attribute  The attribute that names it.
     */
    private static function namesTarget(string $tag, string $attribute): bool
    {
        return preg_match('/\s'.preg_quote($attribute, '/').'="([^"]+)"/', $tag, $named) === 1 && ! str_contains($named[1], self::BLANK) && trim($named[1]) !== '';
    }

    /**
     * Markup without the bodies of a modal: each <x-modal-page>, and each element marked
     * data-mh-modal-body, from its opening tag to the tag that closes it.
     *
     * @param  string  $markup  The markup.
     */
    private static function withoutModalBodies(string $markup): string
    {
        $markup = (string) preg_replace('/<x-modal-page\b.*?<\/x-modal-page>/s', '', $markup);
        $opening = '/<([a-z][\w-]*)(?=[\s>])(?:[^>"\']|"[^"]*"|\'[^\']*\')*?\sdata-mh-modal-body(?=[\s>=])(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i';
        while (preg_match($opening, $markup, $found, PREG_OFFSET_CAPTURE) === 1) {
            $name = $found[1][0];
            $start = $found[0][1];
            $end = strlen($markup);
            $depth = 1;
            preg_match_all('/<(\/?)'.preg_quote($name, '/').'(?=[\s>\/])/i', $markup, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, $start + strlen($found[0][0]));
            foreach ($tags as $tag) {
                $depth += $tag[1][0] === '/' ? -1 : 1;
                if ($depth === 0) {
                    $end = $tag[0][1] + strlen('</'.$name.'>');
                    break;
                }
            }
            $markup = substr($markup, 0, $start).substr($markup, $end);
        }

        return $markup;
    }

    /**
     * The POST forms and confirm boxes of a view that name no target and are no page, each as written.
     *
     * @param  string  $source  The view.
     * @return list<string>
     */
    private static function undeclaredPresses(string $source): array
    {
        $markup = self::withoutModalBodies(self::markup($source));
        $found = [];
        foreach (self::forms($markup) as [$tag, $body]) {
            $declared = self::namesTarget($tag, 'data-mh-target') || preg_match('/\sdata-mh-page\b/', $tag) === 1
                || preg_match(self::SECRET_MARKS, $tag) === 1 || self::holdsSignInSecret($body);
            if (preg_match('/\smethod="post"/i', $tag) === 1 && ! $declared) {
                $found[] = self::shown($tag);
            }
        }
        foreach (self::tags($markup, 'x-confirm-action') as $tag) {
            // A box given `form` writes no form of its own: the form it sends is read above, as any form is.
            if (! self::namesTarget($tag, 'target') && preg_match('/\s:?(?:page|sign-out|form)(?=[\s=>\/])/', $tag) !== 1) {
                $found[] = self::shown($tag);
            }
        }
        foreach (self::PRESS_PARTS as $part) {
            foreach (self::tags($markup, $part) as $tag) {
                if (! self::namesTarget($tag, 'target')) {
                    $found[] = self::shown($tag);
                }
            }
        }

        return $found;
    }

    /**
     * The links of a view marked data-mh-modal that name no target and are no page, each as written.
     *
     * @param  string  $source  The view.
     * @return list<string>
     */
    private static function undeclaredModalLinks(string $source): array
    {
        $found = [];
        $markup = self::markup($source);
        foreach (self::tags($markup, 'a') as $tag) {
            if (preg_match('/\sdata-mh-modal(?=[\s>])/', $tag) === 1 && ! self::namesTarget($tag, 'data-mh-target') && preg_match('/\sdata-mh-page\b/', $tag) !== 1) {
                $found[] = self::shown($tag);
            }
        }
        foreach (self::tags($markup, 'x-button') as $tag) {
            if (preg_match('/\s:?modal(?=[\s>=\/])/', $tag) === 1 && ! self::namesTarget($tag, 'target') && preg_match('/\sdata-mh-page\b/', $tag) !== 1) {
                $found[] = self::shown($tag);
            }
        }
        foreach (self::MODAL_LINK_PARTS as $part) {
            foreach (self::tags($markup, $part) as $tag) {
                if (preg_match('/\s:?target=/', $tag) === 1 && ! self::namesTarget($tag, 'target')) {
                    $found[] = self::shown($tag);
                }
            }
        }

        return $found;
    }

    /**
     * {@see ViewParts::targetsNamed()}
     *
     * @param  string  $source  The view.
     * @return list<string>
     */
    private static function targetsNamed(string $source): array
    {
        return ViewParts::targetsNamed($source);
    }

    /**
     * {@see ViewParts::partsDrawn()}
     *
     * @param  string  $source  The view.
     * @return list<string>
     */
    private static function partsDrawn(string $source): array
    {
        return ViewParts::partsDrawn($source);
    }

    /**
     * What draws a strip of tabs without the region its tabs switch: each page (a view no other view
     * includes) that draws a strip that is a part, in its own markup or in a view it includes, and marks
     * no <x-tab-panel> there; and each strip marked `nested` that its own view does not draw inside an
     * <x-tab-panel>.
     *
     * @param  array<string, string>  $views  Every template, by its path from the frontend's folder.
     * @return list<string>
     */
    private static function tabsWithoutPanel(array $views): array
    {
        $includes = [];
        foreach ($views as $path => $source) {
            preg_match_all('/@include\(\s*\'([\w.\/-]+)\'/', (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source), $named);
            $includes[$path] = array_map(static fn (string $name): string => 'resources/views/'.str_replace('.', '/', $name).'.blade.php', $named[1]);
        }
        $reaches = static function (string $path, string $pattern, array $seen = []) use (&$reaches, $views, $includes): bool {
            if (isset($seen[$path]) || ! isset($views[$path])) {
                return false;
            }
            $seen[$path] = true;
            if (preg_match($pattern, self::markup($views[$path])) === 1) {
                return true;
            }
            foreach ($includes[$path] as $included) {
                if ($reaches($included, $pattern, $seen)) {
                    return true;
                }
            }

            return false;
        };
        $included = array_flip(array_merge(...array_values($includes)));
        $found = [];
        foreach ($views as $path => $source) {
            if ($path === self::TABS) {
                continue;
            }
            if (! isset($included[$path]) && $reaches($path, '/<x-tabs(?=[\s>\/])(?![^>]*\snested(?=[\s>\/=]))/', []) && ! $reaches($path, '/<x-tab-panel(?=[\s>\/])/', [])) {
                $found[] = $path;
            }
            $markup = self::markup($source);
            preg_match_all('/<x-tabs(?=[\s>\/])[^>]*\snested(?=[\s>\/=])[^>]*>/', $markup, $nested, PREG_OFFSET_CAPTURE);
            foreach ($nested[0] as [$tag, $at]) {
                $before = substr($markup, 0, $at);
                if (substr_count($before, '<x-tab-panel') <= substr_count($before, '</x-tab-panel>')) {
                    $found[] = $path.': '.self::shown($tag);
                }
            }
        }

        return $found;
    }

    /**
     * Whether a form's body holds a sign-in secret: an element typed password, an input or a kit field, not marked data-mh-device-secret.
     *
     * @param  string  $body  The form's markup between its tags.
     */
    private static function holdsSignInSecret(string $body): bool
    {
        preg_match_all('/<[A-Za-z][\w:.-]*(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', $body, $tags);
        foreach ($tags[0] as $tag) {
            if (preg_match('/\stype="password"/', $tag) === 1 && preg_match('/\sdata-mh-device-secret\b/', $tag) !== 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The forms of a view that are pages by their secret and still name a target, each as written.
     *
     * @param  string  $source  The view.
     * @return list<string>
     */
    private static function secretsWithTargets(string $source): array
    {
        $found = [];
        foreach (self::forms(self::markup($source)) as [$tag, $body]) {
            $secret = preg_match(self::SECRET_MARKS, $tag) === 1 || self::holdsSignInSecret($body);
            if ($secret && preg_match('/\sdata-mh-target\b/', $tag) === 1) {
                $found[] = self::shown($tag);
            }
        }

        return $found;
    }

    /**
     * The forms of a view that the page sends by itself when it is idle (data-mh-idle-send) and that
     * neither delete nor only go back, each as written. A form deletes by `@method('DELETE')` or by the
     * hidden `_method` field it writes. It only goes back where its tag says `method="get"` as written,
     * holds nothing written in by an echo but its address and its idle seconds, and its body holds no field (no `name`, no
     * `@csrf`, no kit part), so it sends nothing of a person.
     *
     * @param  string  $source  The view.
     * @return list<string>
     */
    private static function idleSendsThatDoNotDeleteOrGoBack(string $source): array
    {
        $deleteField = '<input type="hidden" name="_method" value="DELETE">';
        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
        $source = (string) preg_replace('/@method\(\s*([\'"])DELETE\1\s*\)/i', $deleteField, $source);
        $found = [];
        foreach (self::forms(self::markup($source)) as [$tag, $body]) {
            if (preg_match(self::IDLE_SEND, $tag) === 1 && ! str_contains($body, $deleteField) && ! self::onlyGoesBack($tag, $body)) {
                $found[] = self::shown($tag);
            }
        }

        return $found;
    }

    /**
     * Whether a form only goes to a page and sends nothing: its tag says `method="get"` as written and
     * holds nothing written in by an echo but its address and its idle seconds, and its body holds no field, no `@csrf` and no
     * kit part.
     *
     * @param  string  $tag  The form's tag, as markup.
     * @param  string  $body  What it holds, as markup.
     */
    private static function onlyGoesBack(string $tag, string $body): bool
    {
        $rest = (string) preg_replace('/\s(?:action|data-mh-idle-send)="[^"]*"/', '', $tag);

        return preg_match('/\smethod="get"(?=[\s>])/', $rest) === 1 && ! str_contains($rest, self::BLANK)
            && preg_match('/\sname\s*=|@csrf|<x-|<(?:input|select|textarea)\b/i', $body) !== 1;
    }

    /**
     * {@see ViewParts::markup()}
     *
     * @param  string  $source  The view.
     */
    private static function markup(string $source): string
    {
        return ViewParts::markup($source);
    }

    /**
     * The opening tags of an element in markup, each as written.
     *
     * @param  string  $markup  The markup.
     * @param  string  $name  The element's name.
     * @return list<string>
     */
    private static function tags(string $markup, string $name): array
    {
        preg_match_all('/<'.preg_quote($name, '/').'(?=[\s>\/])(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', $markup, $tags);

        return $tags[0];
    }

    /**
     * The forms in markup, each its opening tag and what it holds.
     *
     * @param  string  $markup  The markup.
     * @return list<array{string, string}>
     */
    private static function forms(string $markup): array
    {
        preg_match_all('/(<form(?=[\s>])(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)(.*?)<\/form>/s', $markup, $forms, PREG_SET_ORDER);

        return array_map(static fn (array $form): array => [$form[1], $form[2]], $forms);
    }

    /**
     * A tag as a finding shows it: on one line, an echo shown as an ellipsis.
     *
     * @param  string  $tag  The tag.
     */
    private static function shown(string $tag): string
    {
        return (string) preg_replace('/\s+/', ' ', str_replace(self::BLANK, '…', $tag));
    }

    /**
     * Every template, by its path from the frontend's folder.
     *
     * @return array<string, string>
     */
    private function views(): array
    {
        $views = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), '.blade.php')) {
                $views[substr($file->getPathname(), strlen(base_path()) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($views);

        return $views;
    }

    /**
     * The frontend's own scripts that read an answer as a document, by their path from its folder; the
     * committed libraries left out.
     *
     * @return list<string>
     */
    private function parsingScripts(): array
    {
        $found = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(public_path('assets'), \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            $path = $file instanceof \SplFileInfo ? substr($file->getPathname(), strlen(base_path()) + 1) : '';
            if (str_ends_with($path, '.js') && ! str_starts_with($path, 'public/assets/vendor/') && preg_match(self::MARKUP_CALLS, (string) file_get_contents(base_path($path))) === 1) {
                $found[] = $path;
            }
        }
        sort($found);

        return $found;
    }
}
