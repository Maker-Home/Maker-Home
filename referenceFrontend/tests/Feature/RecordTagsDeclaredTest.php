<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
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
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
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

    public function test_the_walk_reads_the_writes_that_make_a_record_from_the_contract(): void
    {
        $makes = RecordTagWalk::makesRecord(self::contract());
        $client = (string) file_get_contents(app_path('ApiClient/ApiClient.php'));

        $this->assertContains('recordPaperSignature', $makes);
        $this->assertContains('createDocument', $makes);
        $this->assertNotContains('identifyPerson', $makes, 'A write that names no record makes none.');
        $this->assertNotContains('retireDocument', $makes);
        foreach ($makes as $operation) {
            $this->assertStringContainsString('    public function '.$operation.'(', $client, 'Each is a method of the generated client by the same name.');
        }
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

        $walked = RecordTagWalk::calls($sources, ['changeDocument' => 2, 'retireDocument' => 1], ['addDocumentFiles']);

        $this->assertSame(['sample/Made.php:6', 'sample/Made.php:7', 'sample/Made.php:8', 'sample/Made.php:11', 'sample/Made.php:14'], array_map(static fn (string $fault): string => substr($fault, 0, (int) strpos($fault, ': ')), $walked['faults']));
        $this->assertSame(['App\\Sample\\Made'], $walked['callers']);
        $answeredAlone = RecordTagWalk::calls(['sample/Answered.php' => <<<'PHP'
            <?php
            namespace App\Sample;
            final class Answered
            {
                public function eachAnswered(): void { $made = $this->api->addDocumentFiles('id'); foreach ($made->items as $file) { $this->api->retireDocument($file->id, $file->etag); } }
            }
            PHP], ['retireDocument' => 1], ['addDocumentFiles']);
        $this->assertSame(['faults' => [], 'callers' => []], $answeredAlone, 'A class whose tags the record it made answered alone takes none from a form.');
    }

    public function test_the_walk_takes_an_answered_tag_only_from_a_call_that_takes_the_tag_or_makes_a_record_and_only_for_the_same_record(): void
    {
        $sources = ['sample/Answers.php' => <<<'PHP'
            <?php
            namespace App\Sample;
            use App\Support\Admin\RecordTags;
            final class Answers
            {
                public function identified($request): void { $p = $this->api->identifyPerson($body); $this->api->changePerson($p->id, $change, $p->etag); }
                public function previewed($request): void { $q = $this->api->previewNotification($personId, $body); $this->api->changePerson($personId, $change, $q->etag); }
                public function quoted($request): void { $q = $this->api->quotePrice($body); $this->api->changePerson($q->id, $change, $q->etag); }
                public function otherRecord($request): void { $tag = RecordTags::sent($request); $a = $this->api->changePerson($first, $change, $tag); $this->api->setPersonLegalName($second, $name, $a->etag); }
                public function madeOther($request): void { $made = $this->api->createPerson($body); $this->api->changePerson($personId, $change, $made->etag); }
                public function heldOther($request): void { $etag = RecordTags::sent($request); $named = $this->api->setPersonLegalName($first, $name, $etag); $etag = $named->etag; $this->api->changePerson($second, $change, $etag); }
                public function heldInOther($request): void { $made = $this->api->createPerson($body); $this->api->changePerson($personId, $change, $made->person->etag); }
                public function heldInIdentified($request): void { $p = $this->api->identifyPerson($body); $this->api->changePerson($p->person->id, $change, $p->person->etag); }
            }
            PHP];
        $guarded = ['changePerson' => 2, 'changePersonDateOfBirth' => 2, 'setPersonLegalName' => 2, 'setPersonProfileFields' => 2, 'setSignatureScan' => 2];

        $faults = RecordTagWalk::calls($sources, $guarded, ['createPerson', 'recordPaperSignature'])['faults'];

        $this->assertSame(['sample/Answers.php:6', 'sample/Answers.php:7', 'sample/Answers.php:8', 'sample/Answers.php:9', 'sample/Answers.php:10', 'sample/Answers.php:11', 'sample/Answers.php:12', 'sample/Answers.php:13'], array_map(static fn (string $fault): string => substr($fault, 0, (int) strpos($fault, ': ')), $faults), 'A tag an identification, a preview or a quote answered, or one answered for another record, a record held in an answer among them, is a fault.');

        $chains = ['sample/Chains.php' => <<<'PHP'
            <?php
            namespace App\Sample;
            use App\Support\Admin\RecordTags;
            final class EditDetails
            {
                public function __invoke($request, string $personId): void
                {
                    $etag = RecordTags::sent($request);
                    $named = $this->api->setPersonLegalName($personId, $name, $etag);
                    $etag = $named->etag;
                    $born = $this->api->changePersonDateOfBirth($personId, $birth, $etag);
                    $etag = $born->etag;
                    $changed = $this->api->changePerson($personId, $change, $etag);
                    $etag = $changed->etag;
                    $this->api->setPersonProfileFields($personId, $values, $etag);
                }
            }
            final class PaperSignature
            {
                public function __invoke($request, string $personId): void
                {
                    $signatures = $this->api->recordPaperSignature($personId, $body, $key);
                    foreach ($signatures->items as $signature) {
                        $this->api->setSignatureScan($signature->id, $scan, $signature->etag);
                    }
                }
            }
            final class ChainFromAnswer
            {
                public function __invoke($request, string $personId): void
                {
                    $named = $this->api->setPersonLegalName($personId, $name, $this->api->readPerson($personId)->etag);
                    $this->api->changePerson($personId, $change, $named->etag);
                }
            }
            final class MadeThenChanged
            {
                public function __invoke($request): void
                {
                    $made = $this->api->createPerson($body);
                    $etag = $made->person->etag;
                    $named = $this->api->setPersonLegalName($made->person->id, $name, $etag);
                    $etag = $named->etag;
                    $this->api->changePerson($made->person->id, $change, $etag);
                }
            }
            PHP];

        $walked = RecordTagWalk::calls($chains, $guarded, ['createPerson', 'recordPaperSignature']);

        $this->assertSame(['sample/Chains.php:32'], array_map(static fn (string $fault): string => substr($fault, 0, (int) strpos($fault, ': ')), $walked['faults']), 'Edit details, a paper signature\'s scan and a chain from a record held in what made it pass; a chain whose first call takes a fresh read is a fault at that call.');
        $this->assertSame(['App\\Sample\\ChainFromAnswer', 'App\\Sample\\EditDetails'], $walked['callers'], 'A chain on a record shown is a caller for its first call, so its form carries the tag; a chain from a record just made is not.');
    }

    public function test_the_walk_takes_the_tags_a_save_of_several_calls_carries_only_where_it_starts_from_the_forms_tag(): void
    {
        $sources = ['sample/Several.php' => <<<'PHP'
            <?php
            namespace App\Sample;
            use App\Support\Admin\RecordTags;
            use App\Support\Admin\SeveralCallSave;
            final class SavedInOrder
            {
                public function __invoke($request, string $personId): void
                {
                    $etag = RecordTags::sent($request);
                    $save = new SeveralCallSave($etag);
                    $save->call(fn (string $tag) => $this->api->setPersonLegalName($personId, $name, $tag)->etag);
                    $save->call(fn (string $tag) => $this->api->changePerson($personId, $change, $tag)->etag);
                    $this->api->setPersonProfileFields($personId, $values, $save->etag());
                }
            }
            final class MadeUpAfter
            {
                public function __invoke($request, string $personId): void
                {
                    $save = new SeveralCallSave(RecordTags::sent($request));
                    $save->call(fn (string $tag) => $this->api->setPersonLegalName($personId, $name, $tag)->etag);
                    $tag = '"made-up"';
                    $this->api->changePerson($personId, $change, $tag);
                }
            }
            final class MadeUp
            {
                public function __invoke($request, string $personId): void
                {
                    $save = new SeveralCallSave('"r0"');
                    $save->call(fn (string $tag) => $this->api->changePerson($personId, $change, $tag)->etag);
                    $this->api->setPersonProfileFields($personId, $values, $save->etag());
                }
            }
            PHP];

        $walked = RecordTagWalk::calls($sources, ['changePerson' => 2, 'setPersonLegalName' => 2, 'setPersonProfileFields' => 2]);

        $this->assertSame(['sample/Several.php:23', 'sample/Several.php:31', 'sample/Several.php:32'], array_map(static fn (string $fault): string => substr($fault, 0, (int) strpos($fault, ': ')), $walked['faults']), 'A tag made up after a save\'s call is a fault, though it has the name of the call\'s parameter; a save made from a tag of its own is a fault at each of its calls.');
        $this->assertSame(['App\\Sample\\MadeUp', 'App\\Sample\\MadeUpAfter', 'App\\Sample\\SavedInOrder'], $walked['callers']);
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

    public function test_the_walk_finds_a_self_closing_box_without_the_tag_before_a_box_that_holds_one(): void
    {
        $views = ['sample.blade.php' => <<<'BLADE'
            <x-confirm-action id="bare" :action="route('sample.change')" />
            <x-confirm-action id="held" :action="route('sample.set')"><x-record-tag :etag="$tag" /></x-confirm-action>
            BLADE];

        $untagged = RecordTagWalk::untaggedForms($views, ['sample.change' => 'App\\Sample\\Change', 'sample.set' => 'App\\Sample\\Change'], ['App\\Sample\\Change']);

        $this->assertSame(['sample.blade.php sample.change'], $untagged, 'A box that closes itself holds nothing, so the tag in the box after it does not count for it.');
    }

    /**
     * The walk of the frontend's classes, made once.
     *
     * @return array{faults: list<string>, callers: list<string>}
     */
    private function walked(): array
    {
        return self::$walked ??= RecordTagWalk::calls($this->classes(), $this->guarded(), RecordTagWalk::makesRecord(self::contract()));
    }

    /**
     * The contract's source, beside the frontend's folder.
     */
    private static function contract(): string
    {
        return (string) file_get_contents(dirname(base_path()).'/api/openapi.json');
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
