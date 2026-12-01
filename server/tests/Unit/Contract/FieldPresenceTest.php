<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Services\Contract\TypeSchemas;
use App\Support\Api\AnswerWriter;
use App\Support\Api\Caller;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\SchemaRegistry;
use App\Support\PublicId;
use Tests\Support\Api\ScriptedPermissionAnswer;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\SketchAlwaysShelf;
use Tests\Unit\Contract\Samples\SketchCredit;
use Tests\Unit\Contract\Samples\SketchOwner;
use Tests\Unit\Contract\Samples\SketchShelf;

/**
 * The contract and the answer writer keep one rule of which field is always there (docs/design.md
 * API-1, R129): a field the writer may leave out is never written required, a field it guarantees is,
 * and a record whose required field cannot be written is not given at all.
 */
final class FieldPresenceTest extends TestCase
{
    public function test_a_field_read_alone_is_marked_and_never_required_since_a_row_leaves_it_out(): void
    {
        $registry = new SchemaRegistry(ContractFrame::SCHEMAS);
        $this->app->make(TypeSchemas::class)->resource(SketchShelf::class, $registry);
        $shelf = $registry->all()['sketchShelf'];

        $this->assertSame(['title'], $shelf['required']);
        $this->assertTrue($shelf['properties']['tags']['x-readAlone']);
        $this->assertArrayNotHasKey('x-readAlone', $shelf['properties']['title']);
        $this->assertSame('array', $shelf['properties']['tags']['type'], 'Its @var says what an answer holds, which is never null.');
    }

    public function test_a_field_both_always_there_and_read_alone_stops_the_generator(): void
    {
        $this->expectException(ContractError::class);

        $this->app->make(TypeSchemas::class)->resource(SketchAlwaysShelf::class, new SchemaRegistry(ContractFrame::SCHEMAS));
    }

    public function test_a_field_the_writer_may_leave_out_is_never_required_and_one_it_guarantees_is(): void
    {
        $registry = new SchemaRegistry(ContractFrame::SCHEMAS);
        $this->app->make(TypeSchemas::class)->resource(SketchCredit::class, $registry);
        $schemas = $registry->all();
        // A link's token: a caller not signed in, who is given a person only where it sees something of them.
        $caller = new Caller(CredentialType::Link, PublicId::fromBits(str_repeat("\1", 16)), PublicId::fromBits(str_repeat("\2", 16)), [TokenScope::PayLink]);
        $drawer = PublicId::fromBits(str_repeat("\3", 16));
        $reviewer = PublicId::fromBits(str_repeat("\4", 16));
        $helper = PublicId::fromBits(str_repeat("\5", 16));
        $credit = new SketchCredit('Title', new SketchOwner($drawer, 'Drawer', 'drawer@example.org'), new SketchOwner($reviewer, 'Reviewer', null), new SketchOwner($helper, 'Helper', null));

        $this->assertSame(['title', 'drawer', 'reviewer'], $schemas['sketchCredit']['required'], 'A field of a resource that is not a person\'s is required, a nullable one too, but for one that may be left out.');
        $this->assertSame(['id', 'etag', 'name'], $schemas['sketchOwner']['required'], 'A field of a person\'s record is required only where it is always there.');

        $written = 0;
        foreach ([[[]], [[$drawer, VisibilityClass::Private]], [[$drawer, VisibilityClass::Profile], [$reviewer, VisibilityClass::Private], [$helper, VisibilityClass::Private]]] as $seen) {
            $permissions = new ScriptedPermissionAnswer;
            foreach ($seen as $row) {
                if ($row !== []) {
                    $permissions->see($caller->personId ?? $drawer, ...$row);
                }
            }
            $fields = (new AnswerWriter($permissions))->fields($credit, $caller);
            if ($fields === []) {
                continue;
            }
            $written++;
            $this->assertSame([], array_values(array_diff($schemas['sketchCredit']['required'], array_keys($fields))), 'Every field the contract requires is written.');
            foreach (['drawer', 'reviewer', 'helper'] as $name) {
                if (isset($fields[$name])) {
                    $this->assertSame([], array_values(array_diff($schemas['sketchOwner']['required'], array_keys((array) $fields[$name]))), "The {$name}'s record is written with every field the contract requires.");
                }
            }
        }

        $this->assertSame(2, $written, 'A credit whose drawer the caller sees nothing of is not given; the others are.');
        $onlyDrawer = new ScriptedPermissionAnswer;
        $onlyDrawer->see($caller->personId ?? $drawer, $drawer, VisibilityClass::Private);
        $fields = (new AnswerWriter($onlyDrawer))->fields($credit, $caller);
        $this->assertArrayNotHasKey('helper', $fields, 'A field that may be left out is, where its record is not given.');
        $this->assertNull($fields['reviewer'], 'A nullable field whose record is not given is written null.');
        $this->assertArrayNotHasKey('email', (array) $fields['drawer'], 'A field of a person\'s record the caller may not see is left out.');
    }
}
