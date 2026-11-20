<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Contracts\PathRecordAnswer;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Services\Contract\DeclaredTypes;
use App\Support\Api\AnswerWriter;
use App\Support\Api\Caller;
use App\Support\Api\IfMatchCheck;
use App\Support\Api\IfMatchTag;
use App\Support\Api\NoFieldsShownByRole;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use App\Support\Api\RecordTag;
use App\Support\Api\ResolvedPath;
use App\Support\Api\SeenClasses;
use App\Support\PublicId;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\TestCase;
use Tests\Support\Api\ScriptedPermissionAnswer;

/**
 * The check of a write's `If-Match` against the answer its record gives the caller (docs/design.md API-26):
 * a caller given no answer is asked nothing, and an answer given that carries no tag is a fault of the build
 * that names the operation, never a write let through unchecked.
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

    /**
     * The check, with one record registered under the name `thing` whose answer is the one given.
     *
     * @param  ?object  $answer  What the record's answer gives the caller.
     */
    private function check(?object $answer): IfMatchCheck
    {
        $paths = new PathRecords;
        $paths->registerAnswer('thing', static fn (): PathRecordAnswer => new readonly class($answer) implements PathRecordAnswer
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
            public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?object
            {
                return $this->answer;
            }
        });
        $writer = new AnswerWriter(new ScriptedPermissionAnswer, new NoFieldsShownByRole, new DeclaredTypes, new SeenClasses, new RecordTag(static fn (): array => []));

        return new IfMatchCheck($paths, $writer, new OperationDeclarations);
    }

    /**
     * A write of the setting of a tool's age lines that sent no `If-Match`, past the steps that keep the
     * caller, the path's records and the header.
     */
    private function request(): Request
    {
        $request = Request::create('/api/v1/tools/x/ageLines', 'PUT');
        $route = new Route(['PUT'], 'api/v1/tools/{toolId}/ageLines', ['uses' => 'App\Http\Controllers\Api\Tools\SetToolAgeLines@__invoke']);
        $request->setRouteResolver(static fn (): Route => $route);
        (new Caller(CredentialType::Token, PublicId::fromBits(str_repeat("\1", 16)), PublicId::fromBits(str_repeat("\2", 16)), [TokenScope::Everything]))->keepOn($request);
        (new ResolvedPath([], []))->keepOn($request);
        (new IfMatchTag('thing', null))->keepOn($request);

        return $request;
    }
}
