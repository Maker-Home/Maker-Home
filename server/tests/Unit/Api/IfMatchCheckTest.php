<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Contracts\PathRecordResource;
use App\Contracts\ShapedPathRecordResource;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Support\Api\Caller;
use App\Support\Api\IfMatchCheck;
use App\Support\Api\IfMatchTag;
use App\Support\Api\NoFieldsShownByRole;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use App\Support\Api\RecordShape;
use App\Support\Api\RecordShapes;
use App\Support\Api\RecordTag;
use App\Support\Api\ResolvedPath;
use App\Support\Api\ResourceFieldCatalogue;
use App\Support\Api\ResponseWriter;
use App\Support\Api\VisibleClasses;
use App\Support\Contract\ContractFrame;
use App\Support\Permissions\RoutePermission;
use App\Support\PublicId;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\TestCase;
use Tests\Support\Api\ScriptedAuthorizer;

/**
 * The check of a write's `If-Match` against the answer its record gives the caller (docs/design.md API-26):
 * a caller given no answer is asked nothing, and an answer given that carries no tag is a fault of the build
 * that names the operation, never a write let through unchecked. A record given in several shapes takes the
 * tag of any shape the caller is given: the shapes of the tag's mark are built in their order until one is
 * equal, a tag is never taken for a shape it was not made from, and a caller given any shape is asked the tag.
 */
final class IfMatchCheckTest extends TestCase
{
    public function test_a_caller_given_no_answer_is_asked_nothing(): void
    {
        $this->assertNull($this->check(null)->refusal($this->request()));
    }

    public function test_an_answer_given_with_no_tag_fails_naming_the_operation(): void
    {
        $untagged = new readonly class('Sample')
        {
            /**
             * @param  string  $name  A field of a resource that carries no tag.
             */
            public function __construct(public string $name) {}
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/^setToolAgeLines takes the tag of thing, .* carries none\.$/');
        $this->check($untagged)->refusal($this->request());
    }

    public function test_a_caller_given_no_shape_is_asked_nothing(): void
    {
        $none = fn (): array => [[self::read(), false, static fn (): ?object => null], [self::row(), true, static fn (): ?object => null]];

        foreach ([null, 'W/"r00"', '"r'.str_repeat('0', 32).'"', '"l'.str_repeat('0', 32).'"'] as $sent) {
            $this->assertNull($this->shapedCheck($none())->refusal($this->request($sent)), (string) $sent);
        }
    }

    public function test_a_caller_given_any_shape_is_asked_the_tag(): void
    {
        $rowOnly = fn (): array => [[self::read(), false, static fn (): ?object => null], [self::row(), true, static fn (): object => self::rowRecord('Kept')]];

        $this->assertSame(RefusalCode::IfMatchNeeded, $this->shapedCheck($rowOnly())->refusal($this->request(null))?->code);
        $this->assertSame(RefusalCode::InvalidArgument, $this->shapedCheck($rowOnly())->refusal($this->request('*'))?->code);
        $this->assertSame(RefusalCode::ChangedSinceRead, $this->shapedCheck($rowOnly())->refusal($this->request($this->tagOf(self::readRecord('Kept'), false)))?->code, 'A read tag, to a caller given only a row.');
    }

    public function test_a_read_tag_is_compared_with_the_read_alone(): void
    {
        $built = 0;
        $shapes = [
            [self::read(), false, static fn (): object => self::readRecord('Kept')],
            [self::row(), true, static function () use (&$built): object {
                $built++;

                return self::rowRecord('Kept');
            }],
        ];

        $this->assertNull($this->shapedCheck($shapes)->refusal($this->request($this->tagOf(self::readRecord('Kept'), false))));
        $this->assertSame(0, $built, 'No row is built for a read tag.');
    }

    public function test_a_row_tag_is_taken_from_any_row_shape_and_the_shapes_after_the_equal_one_are_not_built(): void
    {
        $after = 0;
        $shapes = [
            [self::read(), true, static fn (): object => self::readRecord('Kept')],
            [self::row(), true, static fn (): object => self::rowRecord('Kept')],
            [self::other(), true, static function () use (&$after): object {
                $after++;

                return self::otherRecord('Kept');
            }],
        ];

        $this->assertNull($this->shapedCheck($shapes)->refusal($this->request($this->tagOf(self::rowRecord('Kept'), true))));
        $this->assertSame(0, $after);
        $this->assertNull($this->shapedCheck($shapes)->refusal($this->request($this->tagOf(self::otherRecord('Kept'), true))), 'The last shape is tried too.');
    }

    public function test_a_tag_is_taken_only_where_its_own_shape_is_unchanged_for_the_caller(): void
    {
        $moved = [
            [self::read(), true, static fn (): object => self::readRecord('Kept')],
            [self::row(), true, static fn (): object => self::rowRecord('Changed')],
        ];
        $notGiven = [
            [self::read(), true, static fn (): object => self::readRecord('Kept')],
            [self::row(), true, static fn (): ?object => null],
        ];

        $this->assertSame(RefusalCode::ChangedSinceRead, $this->shapedCheck($moved)->refusal($this->request($this->tagOf(self::rowRecord('Kept'), true)))?->code, 'Its shape moved, though another is as it was.');
        $this->assertSame(RefusalCode::ChangedSinceRead, $this->shapedCheck($notGiven)->refusal($this->request($this->tagOf(self::rowRecord('Kept'), true)))?->code, 'A tag of a shape the caller is no longer given.');
        $this->assertSame(RefusalCode::ChangedSinceRead, $this->shapedCheck($moved)->refusal($this->request($this->tagOf(self::readRecord('Kept'), false)))?->code, 'A row\'s fields sent as a read are no tag of the caller\'s.');
    }

    public function test_a_shape_given_with_no_tag_or_not_declared_fails(): void
    {
        $untagged = new readonly class('Sample')
        {
            /**
             * @param  string  $name  A field of a resource that carries no tag.
             */
            public function __construct(public string $name) {}
        };

        try {
            $this->shapedCheck([[$untagged::class, true, static fn (): object => $untagged]], [$untagged::class])->refusal($this->request(null));
            $this->fail('An untagged shape is a fault.');
        } catch (\LogicException $fault) {
            $this->assertMatchesRegularExpression('/^setToolAgeLines takes the tag of thing, and its shape given to the caller, .* carries none\.$/', $fault->getMessage());
        }
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/^The record thing is given in a shape it does not declare/');
        $this->shapedCheck([[self::row(), true, static fn (): object => self::rowRecord('Kept')]], [self::read()])->refusal($this->request(null));
    }

    /**
     * The check, with one record registered under the name `thing` that is given in the shapes given.
     *
     * @param  non-empty-list<array{0: class-string, 1: bool, 2: \Closure(): ?object}>  $shapes  Each shape's class, whether it is a row, and its builder, in order.
     * @param  ?non-empty-list<class-string>  $declared  The classes the answer declares; null for those of the shapes.
     */
    private function shapedCheck(array $shapes, ?array $declared = null): IfMatchCheck
    {
        $built = array_map(static fn (array $shape): RecordShape => new RecordShape($shape[0], $shape[1], $shape[2]), $shapes);
        $classes = $declared ?? array_values(array_unique(array_map(static fn (array $shape): string => $shape[0], $shapes)));
        $paths = new PathRecords;
        $paths->registerResource('thing', static fn (): PathRecordResource => new readonly class($built, $classes) implements ShapedPathRecordResource
        {
            /**
             * @param  non-empty-list<RecordShape>  $built  The shapes it gives.
             * @param  non-empty-list<class-string>  $classes  The classes it declares.
             */
            public function __construct(private array $built, private array $classes) {}

            /**
             * The classes declared.
             *
             * @return non-empty-list<class-string>
             */
            #[\Override]
            public function shapes(): array
            {
                return $this->classes;
            }

            /**
             * The shapes given, whatever the path and the caller.
             *
             * @param  ResolvedPath  $path  The path's records.
             * @param  Caller  $caller  Who is calling.
             */
            #[\Override]
            public function lockAndGet(ResolvedPath $path, Caller $caller): RecordShapes
            {
                return new RecordShapes($this->built);
            }
        });

        return new IfMatchCheck($paths, $this->writer(), new OperationDeclarations(new RoutePermission(new ContractFrame)));
    }

    /**
     * A record's tag as the writer makes it for the caller of {@see Request()}.
     *
     * @param  object  $record  The record.
     * @param  bool  $row  Whether it is written as a row.
     */
    private function tagOf(object $record, bool $row): string
    {
        return (string) $this->writer()->tagOf($record, Caller::of($this->request()), $row);
    }

    /**
     * The answer writer the checks are given.
     */
    private function writer(): ResponseWriter
    {
        return new ResponseWriter(new ScriptedAuthorizer, new NoFieldsShownByRole, new ResourceFieldCatalogue, new VisibleClasses, new RecordTag(static fn (): array => []));
    }

    /**
     * A record's read: its own class of fields.
     *
     * @param  string  $title  Its title.
     */
    private static function readRecord(string $title): object
    {
        return new readonly class(PublicId::fromBytes(str_repeat("\7", 16)), $title)
        {
            /**
             * @param  PublicId  $id  The record.
             * @param  string  $title  Its title.
             */
            public function __construct(public PublicId $id, public string $title) {}
        };
    }

    /**
     * The record as a row of a list that gives it in a class of its own.
     *
     * @param  string  $title  Its title.
     */
    private static function rowRecord(string $title): object
    {
        return new readonly class(PublicId::fromBytes(str_repeat("\7", 16)), $title)
        {
            /**
             * @param  PublicId  $id  The record.
             * @param  string  $heading  Its title, under another name.
             */
            public function __construct(public PublicId $id, public string $heading) {}
        };
    }

    /**
     * The record as a row of a third list.
     *
     * @param  string  $title  Its title.
     */
    private static function otherRecord(string $title): object
    {
        return new readonly class(PublicId::fromBytes(str_repeat("\7", 16)), $title)
        {
            /**
             * @param  PublicId  $id  The record.
             * @param  string  $label  Its title, under a third name.
             */
            public function __construct(public PublicId $id, public string $label) {}
        };
    }

    /**
     * The class of the record's read.
     *
     * @return class-string
     */
    private static function read(): string
    {
        return self::readRecord('')::class;
    }

    /**
     * The class of the record's row.
     *
     * @return class-string
     */
    private static function row(): string
    {
        return self::rowRecord('')::class;
    }

    /**
     * The class of the record's third shape.
     *
     * @return class-string
     */
    private static function other(): string
    {
        return self::otherRecord('')::class;
    }

    /**
     * The check, with one record registered under the name `thing` whose answer is the one given.
     *
     * @param  ?object  $answer  What the record's answer gives the caller.
     */
    private function check(?object $answer): IfMatchCheck
    {
        $paths = new PathRecords;
        $paths->registerResource('thing', static fn (): PathRecordResource => new readonly class($answer) implements PathRecordResource
        {
            /**
             * @param  ?object  $answer  What it answers.
             */
            public function __construct(private ?object $answer) {}

            /**
             * The answer given, whatever the path and the caller.
             *
             * @param  ResolvedPath  $path  The path's records.
             * @param  Caller  $caller  Who is calling.
             */
            #[\Override]
            public function lockAndGet(ResolvedPath $path, Caller $caller): ?object
            {
                return $this->answer;
            }
        });

        return new IfMatchCheck($paths, $this->writer(), new OperationDeclarations(new RoutePermission(new ContractFrame)));
    }

    /**
     * A write of the setting of a tool's age lines, past the steps that keep the caller, the path's records
     * and the header.
     *
     * @param  ?string  $sent  What it sent in `If-Match`; null for nothing.
     */
    private function request(?string $sent = null): Request
    {
        $request = Request::create('/api/v1/tools/x/ageLines', 'PUT');
        $route = new Route(['PUT'], 'api/v1/tools/{toolId}/ageLines', ['uses' => 'App\Http\Controllers\Api\Tools\SetToolAgeLines@__invoke']);
        $request->setRouteResolver(static fn (): Route => $route);
        (new Caller(CredentialType::Token, PublicId::fromBytes(str_repeat("\1", 16)), PublicId::fromBytes(str_repeat("\2", 16)), [TokenScope::Everything]))->keepOn($request);
        (new ResolvedPath([], []))->keepOn($request);
        (new IfMatchTag('thing', $sent))->keepOn($request);

        return $request;
    }
}
