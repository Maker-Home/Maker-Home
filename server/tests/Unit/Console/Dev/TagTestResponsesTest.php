<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Dev;

use App\Support\Dev\TestResponseTags;
use PHPUnit\Framework\TestCase;

/**
 * What `mh dev tag-test-responses` writes (docs/design.md API-26), over fixture files before and after: a
 * body scripted for an operation gains a tag in every record its schema tags, after the id or first, and
 * none in a record the schema does not tag, such as a file; a body written as a constant is walked where
 * it is written; any other array with an `'id'` gains one after it, but for a place in the table of those
 * it leaves; a generated record built with `new` gains one as its argument; and in the server's tests a
 * list of an answer's field names gains `etag` after `id`, and a whole answer compared with a literal is
 * compared without its tags, through `self::` in a class that extends the API test case and otherwise
 * through its short name with its import added in order, as the formatter writes it. A second run
 * changes nothing. A walk that keeps one parsed file at a time writes what a walk that keeps them all does,
 * a body two tests follow into a support class's file let go between them tagged once.
 */
final class TagTestResponsesTest extends TestCase
{
    /** Where the fixture files are. */
    private const string FIXTURES = __DIR__.'/Fixtures/';

    /** The frontend's test the fixture stands for, by its path under the repository. */
    private const string FRONTEND_FILE = 'referenceFrontend/tests/Feature/SampleScreenTest.php';

    /** The server's test the fixture stands for. */
    private const string SERVER_FILE = 'server/tests/Feature/SampleOperationTest.php';

    /** The server's test of a class that extends the API test case through its own test case. */
    private const string SERVER_SUBCLASS_FILE = 'server/tests/Feature/Tools/ReadToolTest.php';

    public function test_the_frontends_records_gain_their_tags_and_a_second_run_changes_nothing(): void
    {
        $tags = $this->tags();

        $written = $tags->frontend([self::FRONTEND_FILE => $this->fixture('FrontendAnswers.before')]);

        $this->assertSame($this->fixture('FrontendAnswers.after'), $written[self::FRONTEND_FILE][0] ?? null);
        $this->assertSame(4, $written[self::FRONTEND_FILE][1], 'The tool, the state, the row and the tool built gain a tag; the picture and the body sent do not.');
        $this->assertSame([], $this->tags()->frontend([self::FRONTEND_FILE => $this->fixture('FrontendAnswers.after')]));
    }

    public function test_the_servers_lists_of_fields_and_whole_answers_take_the_tag_a_hooks_body_is_compared_as_sent_and_a_second_run_changes_nothing(): void
    {
        $written = $this->tags()->server([self::SERVER_FILE => $this->fixture('ServerAnswers.before')]);

        $this->assertSame($this->fixture('ServerAnswers.after'), $written[self::SERVER_FILE][0] ?? null);
        $this->assertSame([], $this->tags()->server([self::SERVER_FILE => $this->fixture('ServerAnswers.after')]));
    }

    public function test_a_whole_answer_is_compared_through_self_in_a_class_that_extends_the_api_test_case(): void
    {
        $files = [
            'server/tests/ApiTestCase.php' => "<?php\n\nnamespace Tests;\n\nabstract class ApiTestCase extends TestCase {}\n",
            'server/tests/Feature/Tools/ToolsTestCase.php' => "<?php\n\nnamespace Tests\\Feature\\Tools;\n\nuse Tests\\ApiTestCase;\n\nabstract class ToolsTestCase extends ApiTestCase {}\n",
            self::SERVER_SUBCLASS_FILE => $this->fixture('ServerSubclass.before'),
        ];

        $written = $this->tags()->server($files);

        $this->assertSame([self::SERVER_SUBCLASS_FILE], array_keys($written));
        $this->assertSame($this->fixture('ServerSubclass.after'), $written[self::SERVER_SUBCLASS_FILE][0]);
        $this->assertSame([], $this->tags()->server([...$files, self::SERVER_SUBCLASS_FILE => $this->fixture('ServerSubclass.after')]));
    }

    public function test_a_walk_that_keeps_one_file_at_a_time_writes_what_one_that_keeps_them_all_does(): void
    {
        $support = 'referenceFrontend/tests/Support/Tools.php';
        $test = static fn (string $name): string => "<?php\n\nnamespace Tests\\Feature;\n\nuse Tests\\Support\\Tools;\n\nfinal class {$name} extends TestCase\n{\n    public function test_it(): void\n    {\n        \$this->api->answer('GET', '/api/v1/tools/one', 200, Tools::LATHE);\n    }\n}\n";
        $files = [
            'referenceFrontend/tests/Feature/AFirstTest.php' => $test('AFirstTest'),
            'referenceFrontend/tests/Feature/BetweenTest.php' => "<?php\n\nnamespace Tests\\Feature;\n\nfinal class BetweenTest extends TestCase {}\n",
            'referenceFrontend/tests/Feature/ZLastTest.php' => $test('ZLastTest'),
            $support => "<?php\n\nnamespace Tests\\Support;\n\nfinal class Tools\n{\n    public const array LATHE = ['id' => 'toolOne', 'name' => 'Lathe', 'picture' => null];\n}\n",
        ];

        $one = $this->tags(1)->frontend($files);

        $this->assertSame($this->tags()->frontend($files), $one);
        $this->assertSame([$support], array_keys($one));
        $this->assertSame(1, substr_count($one[$support][0], "'etag' => "), 'The body is tagged once, however many tests follow it.');
    }

    /**
     * The tagger over a contract of two reads, with the fixture's body sent named as a place it leaves.
     *
     * @param  int  $treesKept  How many parsed files it keeps at once.
     */
    private function tags(int $treesKept = 64): TestResponseTags
    {
        $answer = static fn (string $schema): array => ['200' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/'.$schema]]]]];
        $contract = [
            'paths' => [
                '/api/v1/tools/{toolId}' => ['get' => ['responses' => $answer('tool')]],
                '/api/v1/state' => ['get' => ['responses' => $answer('checkoutState')]],
            ],
            'components' => ['schemas' => [
                'tool' => ['type' => 'object', 'properties' => ['id' => [], 'etag' => [], 'name' => [], 'picture' => ['oneOf' => [['$ref' => '#/components/schemas/toolPicture'], ['type' => 'null']]]]],
                'toolPicture' => ['type' => 'object', 'properties' => ['id' => [], 'type' => []]],
                'checkoutState' => ['type' => 'object', 'properties' => ['etag' => [], 'state' => []]],
            ]],
        ];

        return new TestResponseTags($contract, [self::FRONTEND_FILE => ["'id' => 'sentOne'"]], TestResponseTags::SUPPORT_RECORDS, $treesKept);
    }

    /**
     * A fixture file's text.
     *
     * @param  string  $name  The file's name.
     */
    private function fixture(string $name): string
    {
        return (string) file_get_contents(self::FIXTURES.$name);
    }
}
