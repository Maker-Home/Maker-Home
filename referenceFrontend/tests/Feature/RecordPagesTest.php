<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FormFieldCount;
use Tests\Support\ViewMarkup;
use Tests\TestCase;

/**
 * A form opens in a modal only where it has five fields or fewer, and every record that has a page of
 * its own is edited on that page, under the record head, stepping through its list (docs/codingStandards.md,
 * Pages). Every view and every route is walked, comments removed, and seven rules are held:
 * - A. A modal holds five fields or fewer. Every view, not a component's nor the kit's, that writes
 *   `<x-modal-page>` or marks an element `data-mh-modal-body` by hand is counted, and one of more than
 *   five fields fails. The failure prints every form's count.
 * - B. A record's page stands under the record head. A record's page is a `GET` route under `admin/` whose
 *   path ends in a parameter, with each view its controller's source passes to `view()` or `make()` that
 *   opens `<x-layouts.admin>` and writes neither `<x-modal-page>` nor `data-mh-modal-body`; and a person's
 *   account, by name, whose address ends in a word. A route that is no record's page is left out by its
 *   path, with its reason (NOT_RECORD_PAGES). A route whose controller names no view that is found fails,
 *   and never passes unread. The page fails where it writes `<x-page-header>` and no `<x-record-head>`, or
 *   no `<x-record-section>`, includes followed.
 * - C. A record's fields are open on its page. It fails where a `GET` route at or under the page's path
 *   ends in `/edit`; where an `<x-modal-page>` whose `save` says Save, may say Save or cannot be read is
 *   sent, by any method, to a route at the page's own path or one word under it; where the page writes a
 *   control whose first word is Edit, a `<summary>` among them, outside a row of a table; where a `PATCH`
 *   route stands at the page's path and the page's head is given no `form`; and where a `<form>`, or a
 *   component of the kit whose view writes one (`<x-confirm-action>` among them), stands inside the form the
 *   page's head names, includes followed.
 * - D. A record's page steps through its list. The controller asks `Stepping` for the steps of a list,
 *   named by its route, and the list is registered with a read of its `neighbors`. A page that no list
 *   holds is held to `Steps::backAlone()`, or `OpenedFrom::backAlone()`, which gives it, instead (BACK_ALONE), and a page whose list is its record's
 *   own, as a document's versions, to a `new Steps()` its controller builds itself, naming its previous
 *   and its next (STEPS_BUILT_BY_ITSELF).
 * - E. A record's page has its tabs in its head alone. The head's own row is its tabs (`<x-record-head>`),
 *   and no other tab control stands on the page: it fails a view that writes `<x-record-head>` or
 *   `<x-record-section>` and a tab control, `<x-tabs>` or an element of the class mh-tabs, includes
 *   followed. It has no list of what is not moved.
 * - F. Enter in a field of a record's form presses Save's twin. The head draws the twin before More
 *   (<x-record-head>), so no button that sends the form may stand before it: in every view that writes
 *   `<x-record-head>` naming a form, not a component's, it fails where what stands before the head, or in
 *   its `line`, includes followed, writes that form or a button that sends it by its form attribute
 *   (`<button>`, `<x-button>` or `<x-dropdown.item>` not of the type button or reset, an `<input>` of the
 *   type submit or image, or an `<x-confirm-action>` given that form). It has no list of what is not moved.
 * - G. No card holds an open form. On a record's page, includes followed, a card (`<x-card>`) that stands
 *   outside the form its head names is a card of attached records, and it fails where it holds a
 *   `<form>` sent by any method but GET that holds a field: an `<input>` that is not hidden or a button,
 *   a `<select>`, a `<textarea>`, or a field of the kit (FIELD_COMPONENTS). `<x-confirm-action>` writes its
 *   own form and is not read. It fails too where its Add, a link or `<x-button>` whose words begin with
 *   Add, leads to a page without opening it in the modal (`modal`, `data-mh-modal`): Add opens its form in
 *   the modal or posts with no fields. It has no list of what is not moved.
 *
 * How a form's fields are counted (Tests\Support\FormFieldCount):
 * 1. The views read are the form's view and every view it includes, each read once, at its first place,
 *    with comments and `@php` blocks removed. An include is followed where it is written `@include`,
 *    `@includeWhen` or `@includeIf`, by the first quoted name after it, and by no other way. No
 *    component's view is read.
 * 2. A field component counts one wherever it stands, whatever it draws, a loop included: `<x-field>`,
 *    `<x-choices>`, `<x-repeater>`, `<x-feature::sessions.who-can-come>`, `<x-feature::permissions.permissions>`, `<x-time-before>`. A component
 *    that draws fields is added to the list when it is written.
 * 3. An input, a select or a text area written by hand counts toward the innermost `<fieldset>` that
 *    encloses it, across views, and that fieldset counts one however many it holds. Outside every
 *    fieldset each counts one.
 * 4. A hidden input is not counted, nor an input that is a button.
 * 5. Of the branches of one condition only the largest counts, since a person is shown one of them: `@if`
 *    with its `@elseif` and `@else`, `@unless`, `@isset`, `@switch` with its cases, and `@forelse` with its
 *    `@empty`. A condition with one branch counts that branch. `@can`, `@auth` and `@empty(` are not read:
 *    a form whose views write one fails, until the count is taught it.
 * Groups are the `<legend>`, `<h2>` to `<h4>`, `<x-card>` and `<x-record-section>` tags those views write.
 * A form whose fields the data makes counts what its view writes.
 *
 * What breaks a rule today is named in its list of what is not moved, in order. A name there that now
 * keeps the rule fails the test, so each list only shrinks: a page's package takes its own page out. It
 * holds a rule over every view and route, so it is in the group rules, which `mh test rules` runs before
 * every change is landed.
 */
#[Group('rules')]
final class RecordPagesTest extends TestCase
{
    /** The fields of the kit that a form holds, as rule G reads them. */
    private const array FIELD_COMPONENTS = ['x-field', 'x-choices', 'x-pills-field', 'x-repeater', 'x-feature::sessions.who-can-come', 'x-feature::permissions.permissions', 'x-time-before'];

    /** The most fields a form that opens in a modal writes. */
    private const int MOST_IN_A_MODAL = 5;

    /**
     * Rule A: the forms of more than five fields that still open in a modal, in order.
     *
     * @var list<string>
     */
    private const array FORMS_NOT_MOVED = [
    ];

    /**
     * Rule B: the records' pages that do not stand under the record head yet, by view, in order.
     *
     * @var list<string>
     */
    private const array HEAD_NOT_MOVED = [
    ];

    /**
     * Rule C: the records' pages whose fields are not open on the page yet, by view, in order.
     *
     * @var list<string>
     */
    private const array FIELDS_NOT_MOVED = [
    ];

    /**
     * Rule D: the records' pages that do not step through their list yet, by view, in order.
     *
     * @var list<string>
     */
    private const array STEPS_NOT_MOVED = [
    ];

    /**
     * The routes that end in a parameter and are no record's page, by path, each with why.
     *
     * @var array<string, string>
     */
    private const array NOT_RECORD_PAGES = [
        'admin/agreements/{movedRest?}' => 'An address that moved: it draws no view.',
        'admin/documents/{documentId}/files/{fileId}' => 'It serves a document\'s file: it draws no view.',
        'admin/documents/{documentId}/versions/{versionNumber}/files/{fileId}' => 'It serves a file as a version held it: it draws no view.',
        'admin/sessions/{sessionId}/attendance/registrations/{registrationId}' => 'A line of the roster, drawn by the roster\'s sheet.',
        'admin/feedback/reports/{feedbackReportId}/{part}' => 'It serves a report\'s file: it draws no view.',
        'admin/memberships/{membershipId}/plan/{planId}' => 'The review of a plan change: a step of a flow.',
        'admin/pages/{movedRest?}' => 'An address that moved: it draws no view.',
        'admin/people/{personId}/merges/{mergedPersonId}' => 'A merge: a step of a flow.',
        'admin/plugins/{pluginId}/runs/{importRunId}/links/{personId}' => 'The confirming of an import\'s link: a step of a flow.',
        'admin/taskLists/{taskListKey}' => 'A task list: a list.',
        'admin/reports/{reportKey}' => 'A report: a list.',
        'admin/reports/{reportKey}/runs/{reportRunId}' => 'A report\'s run: a list.',
        'admin/reports/{reportKey}/savedViews/{savedViewId}' => 'A report\'s saved view: a list.',
        'admin/reports/{reportKey}/savedViews/{savedViewId}/runs/{reportRunId}' => 'A saved view\'s run: a list.',
        'admin/roles/people/{personId}' => 'A person\'s roles: a list of the roles given, each with its own acts.',
        'admin/roles/permissions/{permissionKey}' => 'The people who hold a permission: a list.',
        'admin/search/{searchGroupKey}' => 'A search\'s results: a list.',
        'admin/violations/{violationId}/files/{violationFileId}' => 'It serves a violation\'s file: it draws no view.',
    ];

    /**
     * The records' pages whose address ends in a word, by path, each with why it is one.
     *
     * @var array<string, string>
     */
    private const array PAGES_BY_NAME = [
        'admin/people/{personId}/account' => 'A person\'s account: one record, with acts of its own.',
    ];

    /**
     * Rule D: the records' pages that no list holds, by view, each with why; each draws Back alone.
     *
     * @var array<string, string>
     */
    private const array BACK_ALONE = [
        'admin/memberships/show.blade.php' => 'The admin screens have no list of memberships.',
        'admin/money/accounts/show.blade.php' => 'A person has one account, and no list holds accounts.',
        'admin/noShows/appeal.blade.php' => 'The API has no list of no-show appeals.',
        'admin/taskLists/securityEvent.blade.php' => 'The API has no list of security events.',
        'admin/violations/typeShow.blade.php' => 'The API gives no neighbors of a violation type.',
    ];

    /**
     * Rule D: the records' pages that step through a list their controller builds itself, by view, each
     * with why.
     *
     * @var array<string, string>
     */
    private const array STEPS_BUILT_BY_ITSELF = [
        'admin/documents/version.blade.php' => 'A document\'s versions are numbered from one: the version before and after are known by their numbers.',
    ];

    /** A view's includes, each by the view's dotted name. */
    private const string INCLUDES = '/@include(?:If|When|Unless)?\(\s*(?:[^\'"()]*,\s*)?[\'"]([\w.-]+)[\'"]/';

    /** The name of the route a `route()` call in an attribute names. */
    private const string ROUTE_NAMED = '/\broute\(\s*\'([\w.-]+)\'/';

    /** A view a controller's source draws, by its dotted name. */
    private const string DRAWS = '/(?:->make|\bview)\(\s*\'([\w.-]+)\'/';

    /** The list a controller asks `Stepping` for, by its route's name and its operation, each written out or a class's constant. */
    private const string ASKS_STEPPING = '/->(?:steps|ask)\(\s*\$\w+,\s*(?:\'([\w.-]+)\'|\\\\?([A-Z][\w\\\\]*)::([A-Z][A-Z0-9_]*)),\s*(?:\'(\w+)\'|\\\\?([A-Z][\w\\\\]*)::([A-Z][A-Z0-9_]*))/';

    public function test_a_form_in_a_modal_writes_five_fields_or_fewer(): void
    {
        $views = ViewMarkup::views(resource_path('views'));
        $large = [];
        $unread = [];
        $lines = [];
        foreach (FormFieldCount::modalForms($views) as $path) {
            $count = FormFieldCount::of($views, $path);
            $lines[$path] = $count;
            if ($count['fields'] > self::MOST_IN_A_MODAL) {
                $large[] = $path;
            }
            foreach ($count['unread'] as $view) {
                $unread[] = "{$path}: {$view} writes a condition the count does not read.";
            }
        }
        uksort($lines, static fn (string $one, string $other): int => [$lines[$other]['fields'], $one] <=> [$lines[$one]['fields'], $other]);
        $counts = implode("\n", array_map(static fn (string $path, array $count): string => sprintf('%3d fields  %3d groups  %d rows added  %s', $count['fields'], $count['groups'], $count['added'], str_replace('/', '.', substr($path, 0, -strlen('.blade.php')))), array_keys($lines), $lines));

        $this->assertNotSame([], $lines, 'The walk finds the forms that open in a modal.');
        $this->assertSame([], $unread, 'Teach the count the condition, or write the form without it.');
        $new = array_values(array_diff($large, self::FORMS_NOT_MOVED));
        $words = implode("\n", array_map(static fn (string $path): string => "{$path}: this form writes {$lines[$path]['fields']} fields. A form of more than five is a page that is its form.", $new));
        $this->assertSame([], $new, $words."\nEvery form's count:\n".$counts);
        $this->assertSame([], array_values(array_diff(self::FORMS_NOT_MOVED, $large)), "Each of these is no form of more than five fields in a modal now: take it out of FORMS_NOT_MOVED. Every form's count:\n".$counts);
        $this->assertInOrder(self::FORMS_NOT_MOVED, 'FORMS_NOT_MOVED');
    }

    public function test_a_records_page_stands_under_the_record_head(): void
    {
        $views = ViewMarkup::views(resource_path('views'));
        [$pages, $unread] = $this->recordPages($views);
        $faults = [];
        foreach (array_keys($pages) as $path) {
            $whole = implode("\n", $this->withIncludes($path, $views));
            if (str_contains($whole, '<x-page-header') && ! str_contains($whole, '<x-record-head')) {
                $faults[$path][] = 'it writes <x-page-header> and no <x-record-head>';
            }
            if (! str_contains($whole, '<x-record-section')) {
                $faults[$path][] = 'it writes no <x-record-section>';
            }
        }

        $this->assertSame([], $unread, 'A route that ends in a parameter is read, or named in NOT_RECORD_PAGES with its reason.');
        $this->assertListKept($faults, self::HEAD_NOT_MOVED, 'HEAD_NOT_MOVED', 'Each of these records\' pages does not stand under the record head, in sections');
    }

    public function test_a_records_fields_are_open_on_its_page(): void
    {
        $views = ViewMarkup::views(resource_path('views'));
        $router = $this->app->make(Router::class)->getRoutes();
        $routes = $router->getRoutes();
        [$pages] = $this->recordPages($views);
        $modals = $this->modalsThatSave($views);
        $faults = [];
        foreach ($pages as $path => $drawnBy) {
            $head = $this->recordHead($path, $views);
            $form = $head === null ? null : ViewMarkup::attribute($head, 'form');
            $formId = $form === null ? null : $this->value($form['value'], $form['bound'], ViewMarkup::imports($views[$path]));
            foreach ($drawnBy as $page) {
                foreach ($routes as $route) {
                    $under = $route->uri() === $page->uri() || str_starts_with($route->uri(), $page->uri().'/');
                    if ($under && in_array('GET', $route->methods(), true) && str_ends_with($route->uri(), '/edit')) {
                        $faults[$path][] = "{$route->uri()} is an Edit of the record";
                    }
                    if ($route->uri() === $page->uri() && in_array('PATCH', $route->methods(), true) && $form === null) {
                        $faults[$path][] = "{$route->uri()} takes a PATCH and the page's head is given no form";
                    }
                }
                foreach ($modals as $modal => $routeName) {
                    $sentTo = $router->getByName($routeName)?->uri();
                    if ($sentTo !== null && ($sentTo === $page->uri() || preg_match('#^'.preg_quote($page->uri(), '#').'/[A-Za-z]\w*$#', $sentTo) === 1)) {
                        $faults[$path][] = "{$modal} is a form in the modal that saves {$sentTo}, fields of the record not on its page";
                    }
                }
            }
            foreach ($this->editControls($path, $views) as $where) {
                $faults[$path][] = "a control in {$where} says Edit";
            }
            if ($formId !== null) {
                foreach ($this->formsInsideTheForm($path, $formId, $this->withIncludes($path, $views), $views) as $fault) {
                    $faults[$path][] = $fault;
                }
            }
        }

        $this->assertListKept(array_map(static fn (array $found): array => array_values(array_unique($found)), $faults), self::FIELDS_NOT_MOVED, 'FIELDS_NOT_MOVED', 'Each of these records\' pages keeps an Edit of the record or of a part of it, or its form holds a form');
    }

    public function test_a_records_page_steps_through_its_list(): void
    {
        $views = ViewMarkup::views(resource_path('views'));
        [$pages] = $this->recordPages($views);
        $lists = $this->app->make(ListRegistry::class);
        $faults = [];
        foreach ($pages as $path => $drawnBy) {
            foreach ($drawnBy as $page) {
                $source = $this->controllerSource($page) ?? '';
                if (isset(self::BACK_ALONE[$path])) {
                    if (! str_contains($source, 'Steps::backAlone(') && ! str_contains($source, 'OpenedFrom::backAlone(')) {
                        $faults[$path][] = "{$page->uri()}: its controller does not draw Back alone";
                    }
                } elseif (isset(self::STEPS_BUILT_BY_ITSELF[$path])) {
                    if (preg_match('/new Steps\([^;]*\bprevious:[^;]*\bnext:/s', $source) !== 1) {
                        $faults[$path][] = "{$page->uri()}: its controller builds no Steps with a previous and a next";
                    }
                } elseif (preg_match(self::ASKS_STEPPING, $source, $asked) !== 1) {
                    $faults[$path][] = "{$page->uri()}: its controller does not ask Stepping for the steps of its list";
                } else {
                    $asked += array_fill(0, 7, '');
                    $imports = ViewMarkup::imports($source) + [$asked[2] => $this->namespaceOf($source).'\\'.$asked[2], $asked[5] => $this->namespaceOf($source).'\\'.$asked[5]];
                    $listRoute = $asked[1] !== '' ? $asked[1] : $this->value($asked[2].'::'.$asked[3], true, $imports);
                    $listOperation = $asked[4] !== '' ? $asked[4] : $this->value($asked[5].'::'.$asked[6], true, $imports);
                    try {
                        $neighbors = $listRoute === null || $listOperation === null ? null : $lists->named($listRoute, $listOperation)->neighbors;
                    } catch (\LogicException) {
                        $neighbors = null;
                    }
                    if ($neighbors === null) {
                        $faults[$path][] = "{$page->uri()}: the list it names, ".($listRoute ?? 'which cannot be read').', is registered with no neighbors';
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_diff(array_keys(self::BACK_ALONE), array_keys($pages))), 'Each page of BACK_ALONE is a record\'s page.');
        $this->assertSame([], array_values(array_diff(array_keys(self::STEPS_BUILT_BY_ITSELF), array_keys($pages))), 'Each page of STEPS_BUILT_BY_ITSELF is a record\'s page.');
        $this->assertListKept($faults, self::STEPS_NOT_MOVED, 'STEPS_NOT_MOVED', 'Each of these records\' pages does not step through its list');
    }

    public function test_a_records_page_has_no_tab_control_but_its_heads_row(): void
    {
        $views = ViewMarkup::views(resource_path('views'));
        $faults = [];
        foreach (array_keys($views) as $path) {
            if ($this->standsBesideATabControl($path, $views)) {
                $faults[] = $path;
            }
        }

        $this->assertSame([], $faults, 'Each of these draws a tab control on a record\'s page: its tabs are the head\'s own row, one for each section.');
    }

    public function test_no_button_that_sends_a_records_form_stands_before_saves_twin(): void
    {
        $views = ViewMarkup::views(resource_path('views'));
        $heads = [];
        $faults = [];
        foreach (array_keys($views) as $path) {
            $found = str_starts_with($path, 'components/') || str_starts_with($path, 'features/') ? null : $this->sentBeforeTheTwin($path, $views);
            if ($found !== null) {
                $heads[] = $path;
                array_push($faults, ...array_map(static fn (string $fault): string => "{$path}: {$fault}.", $found));
            }
        }
        $sample = [
            'page.blade.php' => '<x-button form="codeForm" name="preview" value="1">Preview</x-button><x-button type="button" form="codeForm">Open</x-button>'
                .'<x-record-head title="Spring" form="codeForm"><x-slot:line><button form="codeForm">Go</button></x-slot:line>'
                .'<x-slot:actions><x-dropdown.item form="codeForm" formaction="/codes/previews">Preview</x-dropdown.item></x-slot:actions></x-record-head>',
            'formFirst.blade.php' => '<form id="{{ \'codeForm\' }}"></form><x-record-head title="Spring" :form="\'codeForm\'" />',
            'kept.blade.php' => '<x-confirm-action id="a" label="A" title="A?" confirm="A" form="otherForm" /><x-record-head title="Spring" form="codeForm"><x-slot:actions><x-button form="codeForm">Preview</x-button></x-slot:actions></x-record-head><form id="codeForm"><x-button>Go</x-button></form>',
        ];

        $this->assertSame(['<x-button> sends codeForm before the head', '<button> sends codeForm before the head'], $this->sentBeforeTheTwin('page.blade.php', $sample), 'A button that sends the form before the head or in its line is found; one that does not send it, and one in More, are not.');
        $this->assertSame(['the form codeForm stands before the head'], $this->sentBeforeTheTwin('formFirst.blade.php', $sample));
        $this->assertSame([], $this->sentBeforeTheTwin('kept.blade.php', $sample), 'A button of another form, and buttons after the twin, keep the rule.');
        $this->assertNotSame([], $heads, 'The walk finds the record heads that name a form.');
        $this->assertSame([], $faults, "A button that sends a record's form stands before Save's twin, so Enter in a field would press it:\n".implode("\n", $faults));
    }

    public function test_a_card_of_attached_records_holds_no_open_form(): void
    {
        $views = ViewMarkup::views(resource_path('views'));
        [$pages] = $this->recordPages($views);
        $faults = [];
        foreach (array_keys($pages) as $path) {
            $head = $this->recordHead($path, $views);
            $form = $head === null ? null : ViewMarkup::attribute($head, 'form');
            $formId = $form === null ? null : $this->value($form['value'], $form['bound'], ViewMarkup::imports($views[$path]));
            foreach ($this->withIncludes($path, $views) as $file => $blade) {
                foreach ($this->openFormsOnCards($blade, $formId) as $fault) {
                    $faults[] = "{$path}, in {$file}: {$fault}";
                }
            }
        }

        $this->assertSame([], array_values(array_unique($faults)), 'Each of these cards of attached records holds an open form, or an Add that is not a modal or a press with no fields.');
        $this->assertSame([], $this->openFormsOnCards(<<<'BLADE'
            <x-card title="Pictures"><x-slot:actions><x-button small :href="route('a')" modal target="p">Add picture</x-button></x-slot:actions>
            <form method="post" action="/first"><x-record-tag :etag="$tag" /><x-button small>Make first</x-button></form>
            <x-confirm-action label="Remove" :action="route('b')" target="p" /><form method="get" action="/find"><input type="search" name="q"></form></x-card>
            BLADE, null), 'A press with no fields, a confirm box and a search pass.');
        $this->assertCount(2, $this->openFormsOnCards(<<<'BLADE'
            <x-card title="Pictures"><x-button :href="route('a')">Add picture</x-button>
            <form method="post" enctype="multipart/form-data" action="/add"><x-field type="file" field="picture" label="Picture" /><x-button>Add</x-button></form></x-card>
            <form id="itemForm" method="post"><x-card title="Details"><x-field field="name" label="Name" /></x-card></form>
            BLADE, 'itemForm'), 'An open form on a card and an Add that leads away fail; the record\'s own form does not.');
    }

    public function test_the_count_follows_its_rule_and_finds_the_forms_that_open_in_a_modal(): void
    {
        $views = [
            'form.blade.php' => <<<'BLADE'
                @php
                    $hidden = '<x-field field="inBlock" />';
                @endphp
                <x-modal-page title="Change it" save="Save" :action="$send">
                    <legend>Name</legend>
                    <x-field field="first" /><x-field field="last" />
                    <fieldset><input type="text" name="a"><input type="text" name="b"><select name="c"></select></fieldset>
                    <fieldset><fieldset><input type="text" name="d"></fieldset></fieldset>
                    <fieldset><input type="hidden" name="e"></fieldset>
                    <input type="submit" value="Go">
                    @if ($one)
                        <x-field field="oneOnly" />
                    @elseif ($two)
                        <x-field field="twoA" /><x-field field="twoB" />
                    @else
                        <x-field field="other" />
                    @endif
                    @forelse ($rows as $row)
                        <x-field field="row" />
                    @empty
                        <p>None.</p>
                    @endforelse
                    @include('part')
                    @include('part')
                    <x-card title="More" id="more"><x-repeater name="rows" /></x-card>
                </x-modal-page>
                BLADE,
            'part.blade.php' => '@unless ($hidden)<select name="f"></select>@endunless',
            'byHand.blade.php' => '<div data-mh-modal-body><x-field field="g" /></div>',
            'unread.blade.php' => '<x-modal-page title="Ask" save="Send">@auth<x-field field="h" />@endauth</x-modal-page>',
            'page.blade.php' => '<form method="post"><x-field field="i" /></form>',
            'components/thing.blade.php' => '<x-modal-page title="Kit" save="Save"></x-modal-page>',
            'kit/sample.blade.php' => '<x-modal-page title="Kit" save="Save"></x-modal-page>',
        ];

        $this->assertSame(['fields' => 9, 'groups' => 2, 'added' => 1, 'unread' => []], FormFieldCount::of($views, 'form.blade.php'), 'Two fields, a fieldset of three, the inner fieldset, the larger branch of two, a row of a loop, a select of a part read once and a repeater; a hidden input, a button, a field in a @php block and the smaller branches count nothing.');
        $this->assertSame(['unread.blade.php'], FormFieldCount::of($views, 'unread.blade.php')['unread'], 'A condition the count does not read is named.');
        $this->assertSame(['byHand.blade.php', 'form.blade.php', 'unread.blade.php'], FormFieldCount::modalForms($views), 'A form in the modal, drawn by the kit or by hand, is found; a page\'s form and a component are not.');
    }

    /**
     * Hold a rule's list of what is not moved: every page or view found at fault is named there, every
     * one named there is still at fault, and the list is in order.
     *
     * @param  array<string, list<string>>  $faults  What is wrong, by page or view.
     * @param  list<string>  $notMoved  The list.
     * @param  string  $name  Its name.
     * @param  string  $rule  What the faults break, for the failure's words.
     */
    private function assertListKept(array $faults, array $notMoved, string $name, string $rule): void
    {
        ksort($faults);
        $found = array_keys($faults);
        $new = array_diff($found, $notMoved);
        $words = implode("\n", array_map(static fn (string $path): string => $path.': '.implode('; ', $faults[$path]).'.', $new));

        $this->assertSame([], array_values($new), $rule.":\n".$words);
        $this->assertSame([], array_values(array_diff($notMoved, $found)), "Each of these keeps the rule now: take it out of {$name}.");
        $this->assertInOrder($notMoved, $name);
    }

    /**
     * Every record's page, by its view, with the routes that draw it; and the routes that end in a
     * parameter whose view cannot be read.
     *
     * @param  array<string, string>  $views  Every view, by path, its comments removed.
     * @return array{array<string, list<Route>>, list<string>}
     */
    private function recordPages(array $views): array
    {
        $routes = $this->app->make(Router::class)->getRoutes()->getRoutes();
        $pages = [];
        $unread = [];
        $known = [];
        foreach ($routes as $route) {
            $uri = $route->uri();
            $known[] = $uri;
            $endsInParameter = preg_match('#/\{\w+\??\}$#', $uri) === 1;
            if (! str_starts_with($uri, 'admin/') || ! in_array('GET', $route->methods(), true)
                || isset(self::NOT_RECORD_PAGES[$uri]) || (! $endsInParameter && ! isset(self::PAGES_BY_NAME[$uri]))) {
                continue;
            }
            preg_match_all(self::DRAWS, $this->actionSource($route) ?? '', $named);
            $drawn = array_values(array_filter(array_map(static fn (string $name): string => str_replace('.', '/', $name).'.blade.php', $named[1]), static fn (string $path): bool => isset($views[$path])));
            if ($drawn === []) {
                $unread[] = "{$uri}: no view its controller draws can be read.";
            }
            foreach (array_unique($drawn) as $path) {
                if (preg_match('/<x-layouts\.admin\b/', $views[$path]) === 1 && ! str_contains($views[$path], '<x-modal-page') && ! str_contains($views[$path], 'data-mh-modal-body')) {
                    $pages[$path][] = $route;
                }
            }
        }
        foreach ([...array_keys(self::NOT_RECORD_PAGES), ...array_keys(self::PAGES_BY_NAME)] as $uri) {
            if (! in_array($uri, $known, true)) {
                $unread[] = "{$uri}: no such route; take it out of its list.";
            }
        }
        ksort($pages);

        $this->assertNotSame([], $pages, 'The walk finds the records\' pages.');

        return [$pages, $unread];
    }

    /**
     * The views of a form in the modal whose `save` says Save, may say Save or cannot be read, each with
     * the name of the route its `action` names. A form whose action cannot be read is not among them.
     *
     * @param  array<string, string>  $views  Every view, by path, its comments removed.
     * @return array<string, string>
     */
    private function modalsThatSave(array $views): array
    {
        $found = [];
        foreach ($views as $path => $blade) {
            if (str_starts_with($path, 'components/') || str_starts_with($path, 'features/') || str_starts_with($path, 'kit/')) {
                continue;
            }
            foreach (ViewMarkup::tags($blade) as $tag) {
                if ($tag['name'] !== 'x-modal-page' || $tag['closing']) {
                    continue;
                }
                $save = ViewMarkup::attribute($tag['attributes'], 'save');
                $action = ViewMarkup::attribute($tag['attributes'], 'action');
                $saves = $save === null || str_contains($save['value'], 'Save') || ($save['bound'] && ! str_contains($save['value'], '\''));
                if ($saves && $action !== null && preg_match(self::ROUTE_NAMED, $action['value'], $named) === 1) {
                    $found[$path] = $named[1];
                }
            }
        }

        return $found;
    }

    /**
     * Where a page writes a control whose first word is Edit outside a row of a table: a button, a link,
     * a `<summary>`, an item of a menu, or the label of `<x-permitted-action>` or `<x-confirm-action>`, in
     * its view or any view it includes.
     *
     * @param  string  $path  The page's view.
     * @param  array<string, string>  $views  Every view, by path, its comments removed.
     * @return list<string> The views it stands in.
     */
    private function editControls(string $path, array $views): array
    {
        $found = [];
        foreach ($this->withIncludes($path, $views) as $view => $blade) {
            $imports = ViewMarkup::imports($blade);
            $tags = ViewMarkup::tags($blade);
            $rows = 0;
            foreach ($tags as $index => $tag) {
                if ($tag['name'] === 'tr' && ! $tag['selfClosing']) {
                    $rows = max(0, $rows + ($tag['closing'] ? -1 : 1));
                }
                if ($tag['closing'] || $rows > 0) {
                    continue;
                }
                $words = [];
                if (in_array($tag['name'], ['x-permitted-action', 'x-confirm-action'], true)) {
                    $label = ViewMarkup::attribute($tag['attributes'], 'label');
                    $words = $label === null ? [] : ($label['bound'] ? ViewMarkup::strings($label['value'], $imports) : [$label['value']]);
                } elseif (! $tag['selfClosing'] && (in_array($tag['name'], ['a', 'button', 'summary', 'x-button', 'x-dropdown.item'], true)
                    || array_intersect(['btn', 'dropdown-item'], ViewMarkup::classes($tag['attributes'])) !== [])) {
                    $words = [ViewMarkup::content($blade, $tags, $index, $imports) ?? ''];
                }
                foreach ($words as $said) {
                    if (preg_match('/^(?:\+|&[a-z]+;|&#\d+;|\s)*Edit\b/', $said) === 1) {
                        $found[] = $view;
                    }
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * The attributes of the `<x-record-head>` a page's view writes, includes followed; null where it
     * writes none.
     *
     * @param  string  $path  The page's view.
     * @param  array<string, string>  $views  Every view, by path, its comments removed.
     */
    private function recordHead(string $path, array $views): ?string
    {
        foreach ($this->withIncludes($path, $views) as $blade) {
            foreach (ViewMarkup::tags($blade) as $tag) {
                if ($tag['name'] === 'x-record-head' && ! $tag['closing']) {
                    return $tag['attributes'];
                }
            }
        }

        return null;
    }

    /**
     * What stands inside the page's form that writes a form of its own: a `<form>`, or a component of the
     * kit whose view writes one (`<x-confirm-action>` among them), in the form's own view or in any view
     * included inside it, includes followed. A form inside a form is not valid, and the browser drops it,
     * so its button would send the page's form.
     *
     * @param  string  $path  The page's view.
     * @param  string  $formId  The id of the form its head names.
     * @param  array<string, string>  $whole  The page's view and every view it includes, by path.
     * @param  array<string, string>  $views  Every view, by path, its comments removed.
     * @return list<string>
     */
    private function formsInsideTheForm(string $path, string $formId, array $whole, array $views): array
    {
        $writers = [];
        foreach ($views as $view => $blade) {
            if (str_starts_with($view, 'components/') && preg_match('/<form\b/', $blade) === 1 && $view !== 'components/layouts/page.blade.php') {
                $writers[] = 'x-'.str_replace('/', '.', substr($view, strlen('components/'), -strlen('.blade.php')));
            }
            if (str_starts_with($view, 'features/') && preg_match('/<form\b/', $blade) === 1) {
                $writers[] = strtolower('x-feature::'.str_replace('/', '.', substr($view, strlen('features/'), -strlen('.blade.php'))));
            }
        }
        foreach ($whole as $file => $blade) {
            $inside = $this->insideForm($formId, $blade);
            if ($inside === null) {
                continue;
            }
            $texts = [$file => $inside];
            preg_match_all(self::INCLUDES, $inside, $included);
            foreach ($included[1] as $name) {
                $texts += $this->withIncludes(str_replace('.', '/', $name).'.blade.php', $views);
            }
            $faults = [];
            foreach ($texts as $where => $text) {
                foreach (ViewMarkup::tags($text) as $tag) {
                    // The kit's combobox holding a value of the form draws no form of its own (<x-combobox value>).
                    $aValue = $tag['name'] === 'x-combobox' && ViewMarkup::attribute($tag['attributes'], 'value') !== null;
                    // A box given `form` sends that form, drawn elsewhere, and writes no form of its own (<x-confirm-action form>).
                    $sendsAnother = $tag['name'] === 'x-confirm-action' && ViewMarkup::attribute($tag['attributes'], 'form') !== null;
                    if (! $tag['closing'] && ! $aValue && ! $sendsAnother && ($tag['name'] === 'form' || in_array($tag['name'], $writers, true))) {
                        $faults[] = "<{$tag['name']}> in {$where} stands inside the page's form {$formId}, which can hold no form";
                    }
                }
            }

            return $faults;
        }

        return ["the form its head names, {$formId}, cannot be found"];
    }

    /**
     * What a view writes between the opening of the form of this id and its own closing tag; null where
     * the view does not open that form.
     *
     * @param  string  $formId  The form's id.
     * @param  string  $blade  The view, its comments removed.
     */
    private function insideForm(string $formId, string $blade): ?string
    {
        $tags = ViewMarkup::tags($blade);
        foreach ($tags as $index => $tag) {
            $id = ViewMarkup::attribute($tag['attributes'], 'id');
            if ($tag['name'] !== 'form' || $tag['closing'] || $id === null) {
                continue;
            }
            $echo = preg_match('/^\{\{\s*(.*?)\s*\}\}$/', $id['value'], $inner) === 1;
            if ($this->value($echo ? $inner[1] : $id['value'], $echo, ViewMarkup::imports($blade)) !== $formId) {
                continue;
            }
            $depth = 0;
            foreach (array_slice($tags, $index + 1) as $later) {
                if ($later['name'] !== 'form') {
                    continue;
                }
                if (! $later['closing']) {
                    $depth++;
                } elseif ($depth > 0) {
                    $depth--;
                } else {
                    return substr($blade, $tag['end'], $later['start'] - $tag['end']);
                }
            }

            return substr($blade, $tag['end']);
        }

        return null;
    }

    /**
     * What breaks rule G in a view: each form with a field, and each Add that leads away, inside a card
     * that stands outside the record's form.
     *
     * @param  string  $blade  The view, its comments removed.
     * @param  ?string  $formId  The id of the form the page's head names; null for none.
     * @return list<string>
     */
    private function openFormsOnCards(string $blade, ?string $formId): array
    {
        $inside = $formId === null ? null : $this->insideForm($formId, $blade);
        if ($inside !== null && $inside !== '') {
            $blade = str_replace($inside, str_repeat(' ', strlen($inside)), $blade);
        }
        $tags = ViewMarkup::tags($blade);
        $imports = ViewMarkup::imports($blade);
        $faults = [];
        $cards = 0;
        foreach ($tags as $index => $tag) {
            if ($tag['name'] === 'x-card' && ! $tag['selfClosing']) {
                $cards += $tag['closing'] ? -1 : 1;

                continue;
            }
            if ($cards <= 0 || $tag['closing']) {
                continue;
            }
            if ($tag['name'] === 'form' && strtolower(ViewMarkup::attribute($tag['attributes'], 'method')['value'] ?? 'get') !== 'get') {
                $fields = 0;
                foreach (array_slice($tags, $index + 1) as $later) {
                    if ($later['name'] === 'form' && $later['closing']) {
                        break;
                    }
                    $type = strtolower(ViewMarkup::attribute($later['attributes'], 'type')['value'] ?? 'text');
                    if (! $later['closing'] && (in_array($later['name'], ['select', 'textarea', ...self::FIELD_COMPONENTS], true)
                        || ($later['name'] === 'input' && ! in_array($type, ['hidden', 'submit', 'button', 'image', 'reset'], true)))) {
                        $fields++;
                    }
                }
                if ($fields > 0) {
                    $faults[] = 'a form with '.$fields.' field'.($fields === 1 ? '' : 's').' stands open on a card';
                }
            }
            $words = in_array($tag['name'], ['a', 'x-button'], true) ? (ViewMarkup::content($blade, $tags, $index, $imports) ?? '') : '';
            if (preg_match('/^\s*\+?\s*Add\b/', $words) === 1 && preg_match('/\s:?href=/', $tag['attributes']) === 1
                && preg_match('/\s(?:modal|data-mh-modal)(?=[\s>=\/]|$)/', ' '.$tag['attributes']) !== 1) {
                $faults[] = "its Add, \"{$words}\", leads to a page and opens no modal";
            }
        }

        return $faults;
    }

    /**
     * The source of the class a route's controller is, or null where it has none.
     *
     * @param  Route  $route  The route.
     */
    private function controllerSource(Route $route): ?string
    {
        $controller = $route->getControllerClass();
        if ($controller === null || ! class_exists($controller)) {
            return null;
        }
        $file = new \ReflectionClass($controller)->getFileName();

        return $file === false ? null : (string) file_get_contents($file);
    }

    /**
     * The source of what a route calls: its controller's class, less the other public methods that answer
     * other routes. Null where it has none.
     *
     * @param  Route  $route  The route.
     */
    private function actionSource(Route $route): ?string
    {
        $source = $this->controllerSource($route);
        $controller = $route->getControllerClass();
        if ($source === null || $controller === null || ! class_exists($controller)) {
            return $source;
        }
        $action = method_exists($controller, $route->getActionMethod()) ? $route->getActionMethod() : '__invoke';
        $lines = explode("\n", $source);
        foreach (new \ReflectionClass($controller)->getMethods(\ReflectionMethod::IS_PUBLIC) as $other) {
            if ($other->getDeclaringClass()->getName() === $controller && ! in_array($other->getName(), [$action, '__construct'], true)) {
                for ($line = (int) $other->getStartLine() - 1; $line < (int) $other->getEndLine(); $line++) {
                    $lines[$line] = '';
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * The namespace a class's source declares.
     *
     * @param  string  $source  The class's source.
     */
    private function namespaceOf(string $source): string
    {
        return preg_match('/^namespace\s+([\w\\\\]+);/m', $source, $found) === 1 ? $found[1] : '';
    }

    /**
     * Whether a view writes a record's head or sections and a tab control, includes followed.
     *
     * @param  string  $path  The view.
     * @param  array<string, string>  $views  Every view, by path, its comments removed.
     */
    private function standsBesideATabControl(string $path, array $views): bool
    {
        $record = false;
        $tabs = false;
        foreach ($this->withIncludes($path, $views) as $blade) {
            foreach (ViewMarkup::tags($blade) as $tag) {
                if (! $tag['closing']) {
                    $record = $record || in_array($tag['name'], ['x-record-head', 'x-record-section'], true);
                    $tabs = $tabs || $tag['name'] === 'x-tabs' || in_array('mh-tabs', ViewMarkup::classes($tag['attributes']), true);
                }
            }
        }

        return $record && $tabs;
    }

    /**
     * What sends the form a view's record head names before Save's twin, which the head draws before More:
     * that form, or a button that sends it by its form attribute, written before the head or in its `line`,
     * includes followed. Null where the view writes no `<x-record-head>` naming a form whose id can be read.
     *
     * @param  string  $path  The view.
     * @param  array<string, string>  $views  Every view, by path, its comments removed.
     * @return ?list<string>
     */
    private function sentBeforeTheTwin(string $path, array $views): ?array
    {
        $blade = $views[$path];
        $imports = ViewMarkup::imports($blade);
        $tags = ViewMarkup::tags($blade);
        $at = null;
        foreach ($tags as $index => $tag) {
            if ($tag['name'] === 'x-record-head' && ! $tag['closing']) {
                $at = $index;
                break;
            }
        }
        $form = $at === null ? null : ViewMarkup::attribute($tags[$at]['attributes'], 'form');
        $formId = $form === null ? null : $this->value($form['value'], $form['bound'], $imports);
        if ($at === null || $formId === null) {
            return null;
        }
        $before = substr($blade, 0, $tags[$at]['start']);
        $inLine = 0;
        for ($next = $at + 1; ! $tags[$at]['selfClosing'] && $next < count($tags) && ! ($tags[$next]['closing'] && $tags[$next]['name'] === 'x-record-head'); $next++) {
            if ($tags[$next]['name'] === 'x-slot:line') {
                if ($tags[$next]['closing'] && $inLine > 0) {
                    $before .= substr($blade, $inLine, $tags[$next]['start'] - $inLine);
                    $inLine = 0;
                } elseif (! $tags[$next]['closing']) {
                    $inLine = $tags[$next]['end'];
                }
            }
        }
        $texts = [$before];
        preg_match_all(self::INCLUDES, $before, $included);
        foreach ($included[1] as $name) {
            array_push($texts, ...array_values($this->withIncludes(str_replace('.', '/', $name).'.blade.php', $views)));
        }
        $faults = [];
        foreach ($texts as $text) {
            $textImports = $imports + ViewMarkup::imports($text);
            foreach (ViewMarkup::tags($text) as $tag) {
                if ($tag['closing']) {
                    continue;
                }
                $named = ViewMarkup::attribute($tag['attributes'], $tag['name'] === 'form' ? 'id' : 'form');
                $echo = $named !== null && preg_match('/^\{\{\s*(.*?)\s*\}\}$/', $named['value'], $inner) === 1;
                if ($named === null || $this->value($echo ? $inner[1] : $named['value'], $echo || $named['bound'], $textImports) !== $formId) {
                    continue;
                }
                $type = strtolower(ViewMarkup::attribute($tag['attributes'], 'type')['value'] ?? '');
                if ($tag['name'] === 'form') {
                    $faults[] = "the form {$formId} stands before the head";
                } elseif ((in_array($tag['name'], ['button', 'x-button', 'x-dropdown.item'], true) && ! in_array($type, ['button', 'reset'], true))
                    || ($tag['name'] === 'input' && in_array($type, ['submit', 'image'], true)) || $tag['name'] === 'x-confirm-action') {
                    $faults[] = "<{$tag['name']}> sends {$formId} before the head";
                }
            }
        }

        return $faults;
    }

    /**
     * A view and every view it includes, each once.
     *
     * @param  string  $path  The view.
     * @param  array<string, string>  $views  Every view, by path.
     * @return array<string, string> By path, the view first.
     */
    private function withIncludes(string $path, array $views): array
    {
        $whole = [];
        $waiting = [$path];
        while ($waiting !== []) {
            $next = array_shift($waiting);
            if (isset($whole[$next]) || ! isset($views[$next])) {
                continue;
            }
            $whole[$next] = $views[$next];
            preg_match_all(self::INCLUDES, $views[$next], $included);
            foreach ($included[1] as $name) {
                $waiting[] = str_replace('.', '/', $name).'.blade.php';
            }
        }

        return $whole;
    }

    /**
     * The value an attribute is given: as written, or where it is bound, a quoted string or a class's
     * constant. Null where it is worked out when the page is drawn.
     *
     * @param  string  $written  What the attribute holds.
     * @param  bool  $bound  Whether it is an expression.
     * @param  array<string, string>  $imports  The classes the view names, by their short names.
     */
    private function value(string $written, bool $bound, array $imports): ?string
    {
        if (! $bound) {
            return $written;
        }
        if (preg_match('/^\'([^\']*)\'$/', trim($written), $quoted) === 1) {
            return $quoted[1];
        }
        if (preg_match('/^\\\\?([A-Z][\w\\\\]*)::([A-Z][A-Z0-9_]*)$/', trim($written), $constant) === 1) {
            $name = ($imports[$constant[1]] ?? $constant[1]).'::'.$constant[2];
            $found = defined($name) ? constant($name) : null;

            return is_string($found) ? $found : null;
        }

        return null;
    }

    /**
     * Hold a list of what is not moved in order, each name once.
     *
     * @param  list<string>  $list  The list.
     * @param  string  $name  Its name.
     */
    private function assertInOrder(array $list, string $name): void
    {
        $sorted = $list;
        sort($sorted);
        $this->assertSame($sorted, array_values(array_unique($list)), "The list {$name} is in order, each name once.");
    }
}
