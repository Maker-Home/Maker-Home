<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ComposedExamples;
use App\Support\Api\Page;
use App\Support\Contract\ContractError;
use App\Support\Contract\SchemaRegistry;
use PHPUnit\Framework\TestCase;

/**
 * A record's example is composed from the examples its classes declare: each its own plain fields (API-9).
 */
final class ComposedExamplesTest extends TestCase
{
    /** A text field's schema. */
    private const array TEXT = ['type' => 'string'];

    public function test_a_record_takes_its_records_examples_one_tag_and_a_page_its_row_with_null_cursors(): void
    {
        $schemas = (new ComposedExamples)->written($this->registry([
            'tool' => ['Tool', $this->object(['id' => self::TEXT, 'etag' => self::TEXT, 'name' => self::TEXT, 'room' => self::ref('room'), 'steward' => ['oneOf' => [self::ref('steward'), ['type' => 'null']]], 'parts' => ['type' => 'array', 'items' => self::ref('part')], 'manual' => self::TEXT + ['x-readAlone' => true]], ['id', 'etag', 'name', 'room', 'steward', 'parts'], ['id' => 'Lt4wQ9zN', 'name' => 'Drill press', 'manual' => 'Focus the lens first.'])],
            'room' => ['Room', $this->object(['name' => self::TEXT], ['name'], ['name' => 'Wood shop'])],
            'steward' => ['Steward', $this->object(['id' => self::TEXT, 'name' => self::TEXT], ['id', 'name'], ['id' => 'Kq7m8sHd', 'name' => 'Sample Steward'])],
            'part' => ['Part', $this->object(['label' => self::TEXT], ['label'], ['label' => 'Exhaust fan'])],
            'toolList' => [Page::class.'<Tool>', $this->object(['items' => ['type' => 'array', 'items' => self::ref('tool')], 'nextCursor' => self::TEXT, 'previousCursor' => self::TEXT], ['items', 'nextCursor', 'previousCursor'])],
            'toolIncluded' => ['the includes of readTool', $this->object(['room' => self::ref('room'), 'parts' => self::ref('partList')], [])],
            'partList' => [Page::class.'<Part>', $this->object(['items' => ['type' => 'array', 'items' => self::ref('part')], 'nextCursor' => self::TEXT, 'previousCursor' => self::TEXT], ['items', 'nextCursor', 'previousCursor'])],
        ]));

        $tool = ['id' => 'Lt4wQ9zN', 'etag' => ComposedExamples::TAG, 'name' => 'Drill press', 'room' => ['name' => 'Wood shop'], 'steward' => ['id' => 'Kq7m8sHd', 'name' => 'Sample Steward'], 'parts' => [['label' => 'Exhaust fan']], 'manual' => 'Focus the lens first.'];
        $this->assertSame([$tool], $schemas['tool']['examples']);
        $row = ['id' => 'Lt4wQ9zN', 'etag' => ComposedExamples::ROW_TAG, 'name' => 'Drill press', 'room' => ['name' => 'Wood shop'], 'steward' => ['id' => 'Kq7m8sHd', 'name' => 'Sample Steward'], 'parts' => [['label' => 'Exhaust fan']]];
        $this->assertSame([['items' => [$row], 'nextCursor' => null, 'previousCursor' => null]], $schemas['toolList']['examples'], 'A row leaves out a field read alone, and carries a row\'s tag.');
        $this->assertSame([['room' => ['name' => 'Wood shop'], 'parts' => ['items' => [['label' => 'Exhaust fan']], 'nextCursor' => null, 'previousCursor' => null]]], $schemas['toolIncluded']['examples']);
    }

    public function test_a_record_with_a_plain_field_and_no_example_has_none_and_so_has_a_record_that_must_hold_it(): void
    {
        $schemas = (new ComposedExamples)->written($this->registry([
            'shelf' => ['Shelf', $this->object(['label' => self::TEXT], ['label'])],
            'bin' => ['Bin', $this->object(['name' => self::TEXT, 'shelf' => self::ref('shelf')], ['name', 'shelf'], ['name' => 'Fasteners'])],
            'drawer' => ['Drawer', $this->object(['name' => self::TEXT, 'shelf' => ['oneOf' => [self::ref('shelf'), ['type' => 'null']]]], ['name'], ['name' => 'Drill bits'])],
            'cart' => ['Cart', $this->object(['bins' => ['type' => 'array', 'items' => self::ref('drawer')]], ['bins'])],
            'makeBinRequest' => ['the input of makeBin', $this->object(['shelf' => self::ref('shelf')], ['shelf'], ['shelf' => ['label' => 'Top']])],
        ]));

        $this->assertArrayNotHasKey('examples', $schemas['shelf']);
        $this->assertArrayNotHasKey('examples', $schemas['bin'], 'A record that must hold one with no example has none.');
        $this->assertSame([['name' => 'Drill bits']], $schemas['drawer']['examples'], 'A field that may be left out and whose record has none is left out.');
        $this->assertSame([['bins' => [['name' => 'Drill bits']]]], $schemas['cart']['examples'], 'A record whose every field holds a record is composed with no example of its own.');
        $this->assertSame([['shelf' => ['label' => 'Top']]], $schemas['makeBinRequest']['examples'], 'What an operation takes is written whole.');
    }

    public function test_an_example_that_gives_a_field_holding_a_record_stops_the_generator(): void
    {
        $registry = $this->registry([
            'room' => ['Room', $this->object(['name' => self::TEXT], ['name'], ['name' => 'Wood shop'])],
            'tool' => ['Tool', $this->object(['room' => self::ref('room'), 'spare' => ['oneOf' => [self::ref('room'), ['type' => 'null']]], 'rooms' => ['type' => 'array', 'items' => self::ref('room')]], ['room', 'spare', 'rooms'], ['room' => ['name' => 'Wood shop'], 'spare' => null, 'rooms' => []])],
        ]);

        try {
            (new ComposedExamples)->written($registry);
            $this->fail('The generator went on.');
        } catch (ContractError $error) {
            $this->assertSame(['the example of tool gives room, which holds a record: the record\'s own example gives it, so leave it out, or give it as null or an empty list'], $error->problems);
        }
    }

    /**
     * A registry of these schemas, each with what defined it.
     *
     * @param  array<string, array{0: string, 1: array<string, mixed>}>  $schemas  Each schema's origin and body, by name.
     */
    private function registry(array $schemas): SchemaRegistry
    {
        $registry = new SchemaRegistry;
        foreach ($schemas as $name => [$origin, $schema]) {
            $registry->reference($name, $origin, static fn (): array => $schema);
        }

        return $registry;
    }

    /**
     * An object's schema.
     *
     * @param  array<string, array<string, mixed>>  $properties  Its fields.
     * @param  list<string>  $required  Those always there.
     * @param  ?array<string, mixed>  $example  Its own example.
     * @return array<string, mixed>
     */
    private function object(array $properties, array $required, ?array $example = null): array
    {
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => $required, 'properties' => $properties];
        if ($example !== null) {
            $schema['examples'] = [$example];
        }

        return $schema;
    }

    /**
     * A reference to a named schema.
     *
     * @return array{'$ref': string}
     */
    private static function ref(string $name): array
    {
        return SchemaRegistry::refTo($name);
    }
}
