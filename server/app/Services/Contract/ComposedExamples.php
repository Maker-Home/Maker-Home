<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Support\Api\Page;
use App\Support\Api\RecordTag;
use App\Support\Contract\ContractError;
use App\Support\Contract\Example;
use App\Support\Contract\SchemaRegistry;

/**
 * The examples of the contract's records, each composed from the examples the classes declare (API-9).
 *
 * A record's {@see Example} gives its own plain fields alone: a field that holds another record, alone, as
 * a list or where it may be null, is left out of it, or is given as null or as an empty list. The
 * generator composes the rest. A field that holds a record takes that record's example, a list of
 * records takes a list of one, and the version tag, `etag`, takes one fixed sample. A page of a list,
 * written for a {@see Page} or declared by a class of its own, has its row's example as its one row,
 * with the fields a row leaves out left out, and both cursors null. A record's includes,
 * `<record>Included`, are the example of each include that has one, under its name, and none where no
 * include has one; the record's own example leaves them out, since only a read that sent `include` gives
 * them. A class that declares no example has one only where every field it has holds a record, or is a
 * page's. A field that may be left out and whose record has no example is left out; a field that must be
 * there and has none leaves its record with none. What an operation takes is not composed: its example
 * is written whole.
 */
final readonly class ComposedExamples
{
    /** The one sample of a record's version tag. */
    public const string TAG = '"r5c0e7a9b3d1f4e2a6b8c0d2e4f6a8b1c"';

    /** The one sample of the version tag of a row of a page. */
    public const string ROW_TAG = '"l5c0e7a9b3d1f4e2a6b8c0d2e4f6a8b1c"';

    /** The fields of a page of a list: its rows, its two cursors, and its count where asked. */
    private const array PAGE = ['items', 'nextCursor', 'previousCursor', 'totalSize', 'totalSizeIsMore'];

    /** The first words of the origin of a record's schema of its includes. */
    private const string INCLUDES = 'the includes of ';

    /** The first words of the origins of what an operation takes, whose examples are written whole. */
    private const array INPUTS = ['the input of ', 'an input object '];

    /** Where a schema is named. */
    private const string REF = '#/components/schemas/';

    /**
     * Every named schema, with each record's example composed where it can be.
     *
     * @param  SchemaRegistry  $registry  The named schemas, and what defined each.
     * @return array<string, array<string, mixed>> The schemas by name, in name order.
     *
     * @throws ContractError When an example gives a field that holds a record.
     */
    public function written(SchemaRegistry $registry): array
    {
        $schemas = $registry->all();
        $origins = [];
        $problems = [];
        foreach ($schemas as $name => $schema) {
            $origins[$name] = (string) $registry->origin($name);
            if (! self::isInput($origins[$name])) {
                $problems = [...$problems, ...$this->givenRecords($name, $schema, $schemas)];
            }
        }
        if ($problems !== []) {
            throw new ContractError($problems);
        }
        /** @var array<string, array<array-key, mixed>|false> $made */
        $made = [];
        $composed = $schemas;
        foreach (array_keys($schemas) as $name) {
            if (self::isInput($origins[$name]) || ! self::isObject($schemas[$name])) {
                continue;
            }
            $cut = false;
            $example = $this->of($name, false, $schemas, $origins, $made, [], $cut);
            if ($example === null) {
                // An example missing a record it must hold is no example of it.
                unset($composed[$name]['examples']);
            } else {
                $composed[$name]['examples'] = [$example];
            }
        }

        return $composed;
    }

    /**
     * Whether a schema is of what an operation takes, by its origin.
     *
     * @param  string  $origin  What defined the schema.
     */
    private static function isInput(string $origin): bool
    {
        foreach (self::INPUTS as $words) {
            if (str_starts_with($origin, $words)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The fields of a record's own example that hold a record, which are composed and so are not given.
     *
     * @param  string  $name  The schema's name.
     * @param  array<string, mixed>  $schema  The schema.
     * @param  array<string, array<string, mixed>>  $schemas  Every schema, by name.
     * @return list<string>
     */
    private function givenRecords(string $name, array $schema, array $schemas): array
    {
        $own = $schema['examples'][0] ?? null;
        $properties = $schema['properties'] ?? null;
        if (! is_array($own) || ! is_array($properties)) {
            return [];
        }
        $problems = [];
        foreach ($own as $field => $value) {
            $property = $properties[$field] ?? null;
            if (! is_array($property) || self::recordOf($property, $schemas) === null || $value === null || $value === []) {
                continue;
            }
            $problems[] = "the example of {$name} gives {$field}, which holds a record: the record's own example gives it, so leave it out, or give it as null or an empty list";
        }

        return $problems;
    }

    /**
     * A schema's example, composed; null where it has none.
     *
     * @param  string  $name  The schema's name.
     * @param  bool  $row  Whether it is written as a row of a page.
     * @param  array<string, array<string, mixed>>  $schemas  Every schema, by name.
     * @param  array<string, string>  $origins  What defined each.
     * @param  array<string, array<array-key, mixed>|false>  $made  The examples composed so far, false for none.
     * @param  list<string>  $within  The schemas being composed, so a record that holds itself ends.
     * @param  bool  $cut  Set where a record that holds itself was met, so what was composed is not kept for another place.
     * @return ?array<array-key, mixed>
     */
    private function of(string $name, bool $row, array $schemas, array $origins, array &$made, array $within, bool &$cut): ?array
    {
        $key = ($row ? 'row ' : '').$name;
        if (isset($made[$key])) {
            return $made[$key] === false ? null : $made[$key];
        }
        if (in_array($name, $within, true)) {
            $cut = true;

            return null;
        }
        if (! isset($schemas[$name])) {
            return null;
        }
        $cutBelow = false;
        $within[] = $name;
        $schema = $schemas[$name];
        $origin = $origins[$name] ?? '';
        $example = $this->record($schema, $row, str_starts_with($origin, self::INCLUDES), $schemas, $origins, $made, $within, $cutBelow);
        if ($cutBelow) {
            $cut = true;
        } else {
            $made[$key] = $example ?? false;
        }

        return $example;
    }

    /**
     * A record's example: its own fields, then each field that holds a record from that record's example,
     * and its tag, in the order of its fields; null where it has none.
     *
     * @param  array<string, mixed>  $schema  The record's schema.
     * @param  bool  $row  Whether it is written as a row of a page.
     * @param  bool  $includes  Whether it is a record's includes, each of which is composed.
     * @param  array<string, array<string, mixed>>  $schemas  Every schema, by name.
     * @param  array<string, string>  $origins  What defined each.
     * @param  array<string, array<array-key, mixed>|false>  $made  The examples composed so far.
     * @param  list<string>  $within  The schemas being composed.
     * @param  bool  $cut  Set where a record that holds itself was met.
     * @return ?array<array-key, mixed>
     */
    private function record(array $schema, bool $row, bool $includes, array $schemas, array $origins, array &$made, array $within, bool &$cut): ?array
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $own = is_array($schema['examples'][0] ?? null) ? $schema['examples'][0] : null;
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $page = self::isPage($schema);
        $example = [];
        foreach ($properties as $field => $property) {
            if (! is_array($property)) {
                continue;
            }
            if ($page && in_array($field, self::PAGE, true)) {
                if ($field === 'items') {
                    $item = self::recordOf($property, $schemas);
                    $one = $item === null ? null : $this->of($item, true, $schemas, $origins, $made, $within, $cut);
                    if ($one === null) {
                        return null;
                    }
                    $example[$field] = [$one];
                } elseif (in_array($field, $required, true)) {
                    // A cursor: the one page holds the whole list.
                    $example[$field] = null;
                }

                continue;
            }
            if ($row && ($property['x-readAlone'] ?? false) === true) {
                continue;
            }
            if ($own !== null && array_key_exists($field, $own)) {
                $example[$field] = $own[$field];

                continue;
            }
            if ($field === RecordTag::FIELD) {
                $example[$field] = $row ? self::ROW_TAG : self::TAG;

                continue;
            }
            $record = self::recordOf($property, $schemas);
            if ($record === null) {
                if ($own === null && ! $includes) {
                    // A plain field no example gives.
                    return null;
                }

                continue;
            }
            if (str_starts_with($origins[$record] ?? '', self::INCLUDES) && ! in_array($field, $required, true)) {
                // Only a read that sent include gives them; its schema of them shows them.
                continue;
            }
            $one = $this->of($record, false, $schemas, $origins, $made, $within, $cut);
            if ($one === null) {
                if (in_array($field, $required, true)) {
                    return null;
                }

                continue;
            }
            $example[$field] = self::isList($property) ? [$one] : $one;
        }
        if ($own === null && $example === []) {
            return null;
        }
        foreach ($own ?? [] as $field => $value) {
            // A field the record does not have is kept, for the check of each example to name.
            if (! array_key_exists($field, $example) && ! isset($properties[$field])) {
                $example[$field] = $value;
            }
        }

        return $example;
    }

    /**
     * The name of the record a field holds, alone, as a list or where it may be null; null for any other field.
     *
     * @param  array<array-key, mixed>  $property  The field's schema.
     * @param  array<string, array<string, mixed>>  $schemas  Every schema, by name.
     */
    public static function recordOf(array $property, array $schemas): ?string
    {
        if (self::isList($property)) {
            return is_array($property['items'] ?? null) ? self::recordOf($property['items'], $schemas) : null;
        }
        if (is_array($property['oneOf'] ?? null)) {
            $records = [];
            foreach ($property['oneOf'] as $one) {
                if (is_array($one) && ($one['type'] ?? null) !== 'null') {
                    $records[] = self::recordOf($one, $schemas);
                }
            }

            return count($records) === 1 ? $records[0] : null;
        }
        $reference = $property['$ref'] ?? null;
        if (! is_string($reference) || ! str_starts_with($reference, self::REF)) {
            return null;
        }
        $name = substr($reference, strlen(self::REF));

        return self::isObject($schemas[$name] ?? []) ? $name : null;
    }

    /**
     * Whether a schema is of a page of a list, by its rows and its two cursors, whether the generator wrote
     * it for a {@see Page} or a resource class declares it, with fields of its own beside them.
     *
     * @param  array<array-key, mixed>  $schema  The schema.
     */
    private static function isPage(array $schema): bool
    {
        $fields = is_array($schema['properties'] ?? null) ? array_keys($schema['properties']) : [];

        return array_diff(['items', 'nextCursor', 'previousCursor'], $fields) === [];
    }

    /**
     * Whether a schema is of an object, a record or a page.
     *
     * @param  array<array-key, mixed>  $schema  The schema.
     */
    private static function isObject(array $schema): bool
    {
        return ($schema['type'] ?? null) === 'object' || isset($schema['properties']);
    }

    /**
     * Whether a field's schema is a list.
     *
     * @param  array<array-key, mixed>  $property  The field's schema.
     */
    private static function isList(array $property): bool
    {
        $type = $property['type'] ?? null;

        return $type === 'array' || (is_array($type) && in_array('array', $type, true));
    }
}
