<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FormFieldCount;
use Tests\Support\ViewMarkup;
use Tests\TestCase;

/**
 * A record is edited by the size of its form, and a record's page is one page in sections
 * (docs/codingStandards.md, Pages). Every view is walked, its comments removed, and three rules are held:
 * - A form that keeps Edit does not grow large. Every view that writes `<x-modal-page>` whose `save` says
 *   Save, may say Save or cannot be read, and every view that writes a form with a button that says Save,
 *   is counted, and one of 26 fields or more fails.
 * - A page that is its form does not grow an Edit again. Every view that writes `<x-record-head>` with
 *   `form` is read with the route that draws it, and it fails where a route whose path starts with the
 *   page's own path ends in `/edit`; where an `<x-modal-page>` names as its `action` the route the page's
 *   own form is sent to; where a `<form>`, or a component of the kit whose view writes one, stands inside
 *   the page's form, includes followed; where the view writes no `<x-record-section>`, or its head is given no
 *   `sections`; and where the page's route, or the view a route draws, cannot be found from the
 *   controller's source. A route it cannot read fails, and never passes unread.
 * - A record's page has no tabs. It fails a view that writes both `<x-record-head>` or
 *   `<x-record-section>` and a strip of tabs, `<x-tabs>` or an element of the class mh-tabs, includes
 *   followed; an `<x-tabs>` given `parameters`, tabs of one record; and a strip of tabs that holds a link
 *   to a `#` of a page.
 *
 * How a form's fields are counted:
 * 1. The views read are the form's view and every view it includes, each read once, at its first place,
 *    with comments and `@php` blocks removed. An include is followed where it is written `@include`,
 *    `@includeWhen` or `@includeIf`, by the first quoted name after it, and by no other way. No
 *    component's view is read.
 * 2. A field component counts one wherever it stands, whatever it draws, in a loop or a branch:
 *    `<x-field>`, `<x-choices>`, `<x-photo-field>`, `<x-repeater>`, `<x-who-can-come>`,
 *    `<x-permissions>`. The test holds the list, and a component that draws fields is added to it when it
 *    is written.
 * 3. An input, a select or a text area written by hand counts toward the innermost `<fieldset>` that
 *    encloses it, and that fieldset counts one however many it holds. Outside every fieldset each counts
 *    one.
 * 4. A fieldset inside a fieldset counts by itself: each counts one where an input written by hand stands
 *    directly in it.
 * 5. An input of an included view stands in the fieldset of the view that includes it, where it stands in
 *    none of its own.
 * 6. A hidden input is not counted, nor an input that is a button. A fieldset that holds hidden inputs
 *    alone counts nothing.
 * 7. No condition is read. A field written in two branches of one view counts twice.
 * Groups are the `<legend>`, `<h2>` to `<h4>`, `<x-card>` and `<x-record-section>` tags those views write.
 * Rows are the fields, less each field after the first inside one element of the class `row`: how tall
 * the form stands, in fields, at the modal's width. The count is Tests\Support\FormFieldCount's, and a
 * failure of the first rule prints every form's count, so a coder reads one by lowering the line for a
 * run.
 *
 * It does not read a form that makes a new record, a form whose fields the data makes, or what a
 * component draws beyond its one.
 *
 * What breaks a rule today is named in its list, in order. A view named there that now keeps the rule
 * fails the test, so each list only shrinks. It holds a rule over every view and route, so it is in the
 * group rules, which `mh test rules` runs before every change is landed.
 */
#[Group('rules')]
final class RecordPagesTest extends TestCase
{
    /** A form is large when its views write this many fields or more. */
    private const int LARGE = 26;

    /**
     * The forms that keep Edit and are large, until their record's page becomes its form, in order.
     *
     * @var list<string>
     */
    private const array LARGE_NOT_MOVED = [
        'admin/events/edit.blade.php',
    ];

    /**
     * The views that draw tabs on a record's page, until their record's page is one page, in order.
     *
     * @var list<string>
     */
    private const array TABS_NOT_MOVED = [];

    /** A view's includes, each by the view's dotted name. */
    private const string INCLUDES = '/@include(?:If|When|Unless)?\(\s*(?:[^\'"()]*,\s*)?[\'"]([\w.-]+)[\'"]/';

    /** The name of the route a `route()` call in an attribute names. */
    private const string ROUTE_NAMED = '/\broute\(\s*\'([\w.-]+)\'/';

    public function test_a_form_that_keeps_edit_does_not_grow_large(): void
    {
        $views = ViewMarkup::views(resource_path('views'));
        $large = [];
        $lines = [];
        foreach (FormFieldCount::editForms($views) as $path) {
            $count = FormFieldCount::of($views, $path);
            $lines[$path] = $count;
            if ($count['fields'] >= self::LARGE) {
                $large[] = $path;
            }
        }
        uksort($lines, static fn (string $one, string $other): int => [$lines[$other]['fields'], $one] <=> [$lines[$one]['fields'], $other]);
        $counts = implode("\n", array_map(static fn (string $path, array $count): string => sprintf('%3d fields  %3d groups  %3d rows  %d rows added  %s', $count['fields'], $count['groups'], $count['rows'], $count['added'], str_replace('/', '.', substr($path, 0, -strlen('.blade.php')))), array_keys($lines), $lines));

        $this->assertNotSame([], $lines, 'The walk finds the forms an Edit opens.');
        $this->assertSame([], array_values(array_diff($large, self::LARGE_NOT_MOVED)), 'Each of these forms writes '.self::LARGE." fields or more: make its record's page its form, as a course's is. Every form's count:\n".$counts);
        $this->assertSame([], array_values(array_diff(self::LARGE_NOT_MOVED, $large)), "Each of these is no large form that keeps Edit now: take it out of LARGE_NOT_MOVED. Every form's count:\n".$counts);
        $this->assertInOrder(self::LARGE_NOT_MOVED, 'LARGE_NOT_MOVED');
    }

    public function test_a_page_that_is_its_form_does_not_grow_an_edit_again(): void
    {
        $views = ViewMarkup::views(resource_path('views'));
        $routes = $this->app->make(Router::class)->getRoutes()->getRoutes();
        $pages = 0;
        $faults = [];
        foreach ($views as $path => $blade) {
            if (str_starts_with($path, 'components/')) {
                continue;
            }
            foreach (ViewMarkup::tags($blade) as $tag) {
                if ($tag['name'] === 'x-record-head' && ! $tag['closing'] && ViewMarkup::attribute($tag['attributes'], 'form') !== null) {
                    $pages++;
                    $faults = [...$faults, ...$this->formPageFaults($path, $tag['attributes'], $views, $routes)];
                }
            }
        }

        $this->assertGreaterThan(0, $pages, 'The walk finds the pages that are their form.');
        $this->assertSame([], $faults, 'A record\'s page that is its form has no Edit of its own beside it.');
    }

    public function test_a_records_page_has_no_tabs(): void
    {
        $views = ViewMarkup::views(resource_path('views'));
        $found = [];
        foreach ($views as $path => $blade) {
            if ($this->tabsFaults($path, $views) !== []) {
                $found[] = $path;
            }
        }

        $this->assertSame([], array_values(array_diff($found, self::TABS_NOT_MOVED)), 'Each of these draws tabs on a record\'s page: make what would be its tabs the page\'s sections. '.implode(' ', array_map(fn (string $path): string => $path.': '.implode('; ', $this->tabsFaults($path, $views)), array_diff($found, self::TABS_NOT_MOVED))));
        $this->assertSame([], array_values(array_diff(self::TABS_NOT_MOVED, $found)), 'Each of these draws no tabs on a record\'s page now: take it out of TABS_NOT_MOVED.');
        $this->assertInOrder(self::TABS_NOT_MOVED, 'TABS_NOT_MOVED');
    }

    public function test_the_count_follows_its_rule_and_finds_the_forms_an_edit_opens(): void
    {
        $views = [
            'form.blade.php' => <<<'BLADE'
                @php
                    $hidden = '<x-field field="inBlock" />';
                @endphp
                <x-modal-page title="Change it" save="Save" :action="$send">
                    <legend>Name</legend>
                    <div class="row"><div class="col"><x-field field="first" /></div><div class="col"><x-field field="last" /></div></div>
                    <fieldset><input type="text" name="a"><input type="text" name="b"><select name="c"></select></fieldset>
                    <fieldset><fieldset><input type="text" name="d"></fieldset></fieldset>
                    <fieldset><input type="hidden" name="e"></fieldset>
                    <input type="submit" value="Go">
                    @include('part')
                    @include('part')
                    <x-card title="More" id="more"><x-repeater name="rows" /></x-card>
                </x-modal-page>
                BLADE,
            'part.blade.php' => '<select name="f"></select>',
            'sendsElsewhere.blade.php' => '<x-modal-page title="Ask" save="Send"><x-field field="g" /></x-modal-page>',
            'unread.blade.php' => '<x-modal-page title="Ask" :save="$save"><x-field field="h" /></x-modal-page>',
            'page.blade.php' => '<form method="post"><x-field field="i" /><x-button variant="primary">Save</x-button></form>',
            'components/thing.blade.php' => '<x-modal-page title="Kit" save="Save"></x-modal-page>',
        ];

        $this->assertSame(['fields' => 6, 'groups' => 2, 'rows' => 5, 'added' => 1], FormFieldCount::of($views, 'form.blade.php'), 'Two fields in one row, a fieldset of three, the inner fieldset, a select of a part read once and a repeater; a hidden input, a button and a field in a @php block count nothing.');
        $this->assertSame(['form.blade.php', 'page.blade.php', 'unread.blade.php'], FormFieldCount::editForms($views), 'A form whose save says Save, cannot be read, or is a form with Save is an Edit form; one that says another word, and a component, are not.');
    }

    /**
     * What is wrong with a record's page that is its form: an Edit beside it, or what cannot be read.
     *
     * @param  string  $path  The page's view.
     * @param  string  $head  The attributes of its `<x-record-head>`.
     * @param  array<string, string>  $views  Every view, by path, its comments removed.
     * @param  array<int, Route>  $routes  Every route.
     * @return list<string>
     */
    private function formPageFaults(string $path, string $head, array $views, array $routes): array
    {
        $faults = [];
        $whole = $this->withIncludes($path, $views);
        $form = ViewMarkup::attribute($head, 'form') ?? ['value' => '', 'bound' => true];
        $formId = $this->value($form['value'], $form['bound'], ViewMarkup::imports($views[$path]));
        if (! str_contains(implode("\n", $whole), '<x-record-section')) {
            $faults[] = "{$path}: it writes no <x-record-section>.";
        }
        if (ViewMarkup::attribute($head, 'sections') === null) {
            $faults[] = "{$path}: its head is given no sections.";
        }
        $sentTo = $formId === null ? null : $this->formRoute($formId, $whole);
        if ($sentTo === null) {
            $faults[] = "{$path}: the form its head names, or the route that form is sent to, cannot be read.";
        }
        $faults = [...$faults, ...($formId === null ? [] : $this->formsInsideTheForm($path, $formId, $whole, $views))];
        $drawnBy = $this->routesDrawing($path, $routes);
        if ($drawnBy === []) {
            $faults[] = "{$path}: no route's controller draws it, as the controller's source says.";
        }
        foreach ($drawnBy as $page) {
            foreach ($routes as $route) {
                if (str_starts_with($route->uri(), $page->uri()) && str_ends_with($route->uri(), '/edit')) {
                    $faults[] = "{$path}: {$route->uri()} is an Edit of the record whose page is its form.";
                }
            }
        }
        foreach ($views as $other => $blade) {
            foreach (ViewMarkup::tags($blade) as $tag) {
                $action = ViewMarkup::attribute($tag['attributes'], 'action');
                if ($sentTo !== null && $tag['name'] === 'x-modal-page' && ! $tag['closing'] && $action !== null
                    && preg_match(self::ROUTE_NAMED, $action['value'], $named) === 1 && $named[1] === $sentTo) {
                    $faults[] = "{$path}: {$other} is a form in the modal sent where the page's own form is, {$sentTo}.";
                }
            }
        }

        return $faults;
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
                    if (! $tag['closing'] && ($tag['name'] === 'form' || in_array($tag['name'], $writers, true))) {
                        $faults[] = "{$path}: <{$tag['name']}> in {$where} stands inside the page's form {$formId}, which can hold no form.";
                    }
                }
            }

            return $faults;
        }

        return [];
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
     * The name of the route the form of this id is sent to, or null where it cannot be read.
     *
     * @param  string  $formId  The form's id.
     * @param  array<string, string>  $whole  The page's view and every view it includes, by path.
     */
    private function formRoute(string $formId, array $whole): ?string
    {
        foreach ($whole as $blade) {
            foreach (ViewMarkup::tags($blade) as $tag) {
                $id = ViewMarkup::attribute($tag['attributes'], 'id');
                $action = ViewMarkup::attribute($tag['attributes'], 'action');
                if ($tag['name'] !== 'form' || $tag['closing'] || $id === null || $action === null) {
                    continue;
                }
                $echo = preg_match('/^\{\{\s*(.*?)\s*\}\}$/', $id['value'], $inner) === 1;
                if ($this->value($echo ? $inner[1] : $id['value'], $echo, ViewMarkup::imports($blade)) === $formId) {
                    return preg_match(self::ROUTE_NAMED, $action['value'], $named) === 1 ? $named[1] : null;
                }
            }
        }

        return null;
    }

    /**
     * The routes whose controller's source draws this view, by its dotted name: those that answer GET.
     *
     * @param  string  $path  The view.
     * @param  array<int, Route>  $routes  Every route.
     * @return list<Route>
     */
    private function routesDrawing(string $path, array $routes): array
    {
        $name = str_replace('/', '.', substr($path, 0, -strlen('.blade.php')));
        $drawing = [];
        foreach ($routes as $route) {
            $controller = $route->getControllerClass();
            if ($controller === null || ! class_exists($controller) || ! in_array('GET', $route->methods(), true)) {
                continue;
            }
            $source = (string) file_get_contents((string) new \ReflectionClass($controller)->getFileName());
            if (preg_match('/(?:->make|\bview)\(\s*\''.preg_quote($name, '/').'\'/', $source) === 1) {
                $drawing[] = $route;
            }
        }

        return $drawing;
    }

    /**
     * What is wrong with a view about tabs: tabs beside a record's head or sections, tabs of one record,
     * or a tab that jumps within a page.
     *
     * @param  string  $path  The view.
     * @param  array<string, string>  $views  Every view, by path, its comments removed.
     * @return list<string>
     */
    private function tabsFaults(string $path, array $views): array
    {
        $faults = [];
        $whole = $this->withIncludes($path, $views);
        $record = false;
        $tabs = false;
        foreach ($whole as $blade) {
            foreach (ViewMarkup::tags($blade) as $tag) {
                if (! $tag['closing']) {
                    $record = $record || in_array($tag['name'], ['x-record-head', 'x-record-section'], true);
                    $tabs = $tabs || $tag['name'] === 'x-tabs' || in_array('mh-tabs', ViewMarkup::classes($tag['attributes']), true);
                }
            }
        }
        if ($record && $tabs) {
            $faults[] = 'a strip of tabs beside a record\'s head or sections';
        }
        $tags = ViewMarkup::tags($views[$path]);
        foreach ($tags as $at => $tag) {
            if ($tag['closing']) {
                continue;
            }
            if ($tag['name'] === 'x-tabs' && ViewMarkup::attribute($tag['attributes'], 'parameters') !== null) {
                $faults[] = 'tabs given parameters, the pages of one record';
            }
            if (in_array('mh-tabs', ViewMarkup::classes($tag['attributes']), true) && ! $tag['selfClosing']) {
                for ($next = $at + 1; $next < count($tags) && ! ($tags[$next]['closing'] && $tags[$next]['name'] === $tag['name']); $next++) {
                    $href = ViewMarkup::attribute($tags[$next]['attributes'], 'href');
                    if ($tags[$next]['name'] === 'a' && $href !== null && str_contains($href['value'], '#')) {
                        $faults[] = 'a tab that jumps within a page';
                    }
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
     * Hold a list of what is not moved in order, each view once.
     *
     * @param  list<string>  $list  The list.
     * @param  string  $name  Its name.
     */
    private function assertInOrder(array $list, string $name): void
    {
        $sorted = $list;
        sort($sorted);
        $this->assertSame($sorted, array_values(array_unique($list)), "The list {$name} is in order, each view once.");
    }
}
