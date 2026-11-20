<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Routing\Router;
use Tests\Support\RecordTagWalk;
use Tests\TestCase;

/**
 * A save is made from the version it was drawn from, and the check of it runs again on every change
 * (docs/design.md API-26, App\Support\Admin\RecordTags; {@see RecordTagWalk}): every call of a client method
 * that takes `$ifMatch` gives it `RecordTags::sent()` of the request, and every form, form's own page and
 * box that asks first, sent to a route whose controller makes such a call, carries the tag by the kit.
 *
 * The forms not yet moved onto the tag wait in a table, one file per area of the server's sweeps
 * (tests/Support/NotYetTagged/<Area>.php, each a class whose `FORMS` lists each form as its template's path
 * and the route it is sent to). The table only shrinks: a row whose form now carries the tag, or that names
 * no such form, fails, so it is taken out in the change that moves the form.
 */
final class RecordTagsDeclaredTest extends TestCase
{
    /** @var ?array{faults: list<string>, callers: list<string>} The walk of the frontend's classes, made once for the class's tests. */
    private static ?array $walked = null;

    public function test_every_call_that_takes_the_tag_gives_it_the_tag_the_form_sent(): void
    {
        $walked = $this->walked();

        $this->assertSame([], $walked['faults']);
        $this->assertNotSame([], $walked['callers'], 'The walk finds the calls it holds.');
    }

    public function test_every_form_sent_to_a_route_that_takes_the_tag_carries_it_by_the_kit(): void
    {
        $untagged = RecordTagWalk::untaggedForms($this->views(), $this->routes(), $this->walked()['callers']);
        $waiting = self::notYetTagged();

        $this->assertSame([], array_values(array_diff($untagged, $waiting)), 'Each form carries the tag by the kit, or waits in tests/Support/NotYetTagged.');
        $this->assertSame([], array_values(array_diff($waiting, $untagged)), 'A row whose form carries the tag now, or names none, is taken out of the table.');
    }

    public function test_the_walk_reads_the_clients_writes_by_their_method(): void
    {
        $writes = RecordTagWalk::writes((string) file_get_contents(app_path('ApiClient/ApiClient.php')));

        $this->assertContains('retireDocument', $writes);
        $this->assertContains('recordPaperSignature', $writes, 'A write that takes no tag is a write too.');
        $this->assertNotContains('readDocument', $writes);
    }

    public function test_the_walk_finds_a_tag_made_up_or_read_by_hand_and_a_tag_carried_through_a_service_and_takes_one_a_write_answered(): void
    {
        $sources = ['sample/Made.php' => <<<'PHP'
            <?php
            namespace App\Sample;
            use App\Support\Admin\RecordTags;
            final class Made
            {
                public function made(): void { $this->api->changeDocument('id', $body, '"r0"'); }
                public function byHand($request): void { $this->api->retireDocument('id', $request->input('etag')); }
                public function fromRead($request): void { $tag = $this->api->readDocument('id')->etag; $this->api->retireDocument('id', $tag); }
                public function sent($request): void { $tag = RecordTags::sent($request); $this->service->forward('id', $tag); }
                public function forward(string $id, string $tag): void { $this->api->retireDocument($id, $tag); }
                public function forwardedWrong(): void { $this->service->forward('id', 'made up'); }
                public function answered($request): void { $tag = RecordTags::sent($request); $changed = $this->api->changeDocument('id', $body, $tag); $tag = $changed->etag; $this->api->retireDocument('id', $tag); }
                public function eachAnswered($request): void { $made = $this->api->addDocumentFiles('id'); foreach ($made->items as $file) { $this->api->retireDocument($file->id, $file->etag); } }
                public function eachRead($request): void { $read = $this->api->readDocument('id'); foreach ($read->items as $file) { $this->api->retireDocument($file->id, $file->etag); } }
            }
            PHP];

        $walked = RecordTagWalk::calls($sources, ['changeDocument' => 2, 'retireDocument' => 1], ['addDocumentFiles', 'changeDocument', 'retireDocument']);

        $this->assertSame(['sample/Made.php:6', 'sample/Made.php:7', 'sample/Made.php:8', 'sample/Made.php:11', 'sample/Made.php:14'], array_map(static fn (string $fault): string => substr($fault, 0, (int) strpos($fault, ': ')), $walked['faults']));
        $this->assertSame(['App\\Sample\\Made'], $walked['callers']);
        $answeredAlone = RecordTagWalk::calls(['sample/Answered.php' => <<<'PHP'
            <?php
            namespace App\Sample;
            final class Answered
            {
                public function eachAnswered(): void { $made = $this->api->addDocumentFiles('id'); foreach ($made->items as $file) { $this->api->retireDocument($file->id, $file->etag); } }
            }
            PHP], ['retireDocument' => 1], ['addDocumentFiles', 'retireDocument']);
        $this->assertSame(['faults' => [], 'callers' => []], $answeredAlone, 'A class whose tags a write answered alone takes none from a form.');
    }

    public function test_the_walk_finds_a_form_a_page_and_a_box_sent_to_such_a_route_without_the_tag(): void
    {
        $views = ['sample.blade.php' => <<<'BLADE'
            {{-- <form action="{{ route('sample.change') }}"></form> is a comment. --}}
            <form method="post" action="{{ route('sample.change', ['id' => 1]) }}">@csrf</form>
            <form method="post" action="{{ route('sample.change', ['id' => 1]) }}">@csrf <x-record-tag :etag="$tag" /></form>
            <form method="post" action="{{ route('sample.other') }}">@csrf</form>
            <x-modal-page title="Edit" :action="route($routes.'set', ['id' => 1])" save="Save">Fields</x-modal-page>
            <x-confirm-action id="box" :action="route('sample.change')" :etag="$tag" />
            BLADE];

        $untagged = RecordTagWalk::untaggedForms($views, ['sample.change' => 'App\\Sample\\Change', 'sample.set' => 'App\\Sample\\Change', 'sample.other' => 'App\\Sample\\Other'], ['App\\Sample\\Change']);

        $this->assertSame(['sample.blade.php sample.change', 'sample.blade.php sample.set'], $untagged, 'The bare form and the page are found; the tagged form, the tagged box and a route that takes no tag are not.');
    }

    /**
     * The walk of the frontend's classes, made once.
     *
     * @return array{faults: list<string>, callers: list<string>}
     */
    private function walked(): array
    {
        return self::$walked ??= RecordTagWalk::calls($this->classes(), $this->guarded(), RecordTagWalk::writes((string) file_get_contents(app_path('ApiClient/ApiClient.php'))));
    }

    /**
     * The generated client's methods that take the tag, each with the place of its argument.
     *
     * @return array<string, int>
     */
    private function guarded(): array
    {
        $guarded = RecordTagWalk::guarded((string) file_get_contents(app_path('ApiClient/ApiClient.php')));
        $this->assertNotSame([], $guarded, 'The generated client has methods that take the tag.');

        return $guarded;
    }

    /**
     * Every class of the frontend but the generated client, by its path from the frontend's folder.
     *
     * @return array<string, string>
     */
    private function classes(): array
    {
        $classes = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && ! str_starts_with($file->getPathname(), app_path('ApiClient').'/')) {
                $classes[substr($file->getPathname(), strlen(base_path()) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($classes);

        return $classes;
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
     * Every named route's controller, by the route's name.
     *
     * @return array<string, string>
     */
    private function routes(): array
    {
        $routes = [];
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            $name = $route->getName();
            $controller = $name === null ? null : $route->getControllerClass();
            if ($name !== null && $controller !== null) {
                $routes[$name] = $controller;
            }
        }

        return $routes;
    }

    /**
     * The forms not yet moved onto the tag, from every area's file of the table.
     *
     * @return list<string>
     */
    private static function notYetTagged(): array
    {
        $rows = [];
        foreach (glob(base_path('tests/Support/NotYetTagged/*.php')) ?: [] as $file) {
            $class = 'Tests\\Support\\NotYetTagged\\'.basename($file, '.php');
            $forms = class_exists($class) && defined($class.'::FORMS') ? constant($class.'::FORMS') : null;
            foreach (is_array($forms) ? $forms : [] as $form) {
                if (is_string($form)) {
                    $rows[] = $form;
                }
            }
        }
        sort($rows);

        return $rows;
    }
}
