<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\DeclaredTypes;
use App\Support\Contract\DocType;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Contract\Samples\SketchAnswer;
use Tests\Unit\Contract\Samples\Sketches\ListSketches;
use Tests\Unit\Contract\Samples\Sketches\ReadSketch;

/**
 * Doc comment types are read as PHP resolves names in their file, and nothing outside the small grammar
 * is read at all.
 */
final class DeclaredTypesTest extends TestCase
{
    public function test_a_name_is_resolved_through_the_files_imports_else_its_namespace(): void
    {
        $types = new DeclaredTypes;
        $context = new \ReflectionClass(ListSketches::class);

        $this->assertEquals([new DocType('App\Support\Api\Page', [[new DocType(SketchAnswer::class)]]), new DocType('App\Support\Refusal')], $types->parse('Page<SketchAnswer>|Refusal', $context));
        $this->assertEquals([new DocType('Tests\Unit\Contract\Samples\Sketches\ReadSketch'), new DocType('null')], $types->parse('?ReadSketch', $context));
        $this->assertEquals([new DocType('list', [[new DocType('list', [[new DocType('int')]])]])], $types->parse('list<list<int>>', $context));
        $this->assertEquals([new DocType('Other\Thing')], $types->parse('\Other\Thing', $context));
    }

    public function test_text_outside_the_grammar_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new DeclaredTypes)->parse('array{id: int}', new \ReflectionClass(ListSketches::class));
    }

    public function test_a_parameters_type_and_description_and_a_classs_summary_are_read(): void
    {
        $types = new DeclaredTypes;
        $constructor = (new \ReflectionClass(SketchAnswer::class))->getConstructor();
        $this->assertNotNull($constructor);

        $this->assertSame(['type' => 'list<SketchTag>', 'description' => 'Its tags.'], $types->parameter($constructor, 'tags'));
        $this->assertNull($types->parameter($constructor, 'nothing'));
        $this->assertSame('Page<SketchAnswer>|Refusal', $types->returned(new \ReflectionMethod(ListSketches::class, '__invoke')));
        $this->assertSame('Read one sketch', $types->summary(new \ReflectionClass(ReadSketch::class)));
    }
}
