<?php

declare(strict_types=1);

namespace App\Services\Contract;

/**
 * Checks a decoded JSON value against a schema of the forms the generator writes (docs/design.md API-1):
 * references to named schemas, `oneOf`, `type` (one or a list), `enum`, `const`, `format` (`date-time`,
 * `date`, `email`, `uri`, `binary`), `pattern`, the length, number, item and field bounds, `uniqueItems`,
 * `properties` with `required` and `additionalProperties`, and `items`. Anything else in a schema says
 * nothing a value could break, such as a description or an `x-` field. A pattern is read as JSON Schema
 * reads one: a character named `\uHHHH` in it is that character, and `$` is the very end of the text.
 *
 * The value is decoded with objects as `\stdClass`, so an empty object and an empty list stay apart.
 */
final readonly class SchemaValidator
{
    /**
     * Everything about a value that its schema does not allow.
     *
     * @param  \stdClass|array<mixed>|scalar|null  $value  The decoded value.
     * @param  array<string, mixed>  $schema  The schema.
     * @param  array<string, array<string, mixed>>  $schemas  The named schemas a reference may name.
     * @param  string  $at  Where the value is, for a problem: `body`, `body.items[0].endsAt`.
     * @return list<string>
     */
    public function problems(mixed $value, array $schema, array $schemas, string $at = 'body'): array
    {
        if (isset($schema['$ref'])) {
            $name = substr((string) $schema['$ref'], strlen('#/components/schemas/'));
            $named = $schemas[$name] ?? null;

            return $named === null ? ["{$at}: the schema {$name} is not defined"] : $this->problems($value, $named, $schemas, $at);
        }
        if (isset($schema['oneOf']) && is_array($schema['oneOf'])) {
            $matching = 0;
            foreach ($schema['oneOf'] as $alternative) {
                /** @var array<string, mixed> $alternative */
                if ($this->problems($value, $alternative, $schemas, $at) === []) {
                    $matching++;
                }
            }

            return $matching === 1 ? [] : ["{$at}: matches {$matching} of the alternatives, where it matches one"];
        }
        if (isset($schema['type'])) {
            $types = is_array($schema['type']) ? $schema['type'] : [$schema['type']];
            if (! in_array($this->typeOf($value), $types, true) && ! (in_array('number', $types, true) && is_int($value))) {
                return ["{$at}: is ".$this->typeOf($value).', where it is '.implode(' or ', $types)];
            }
        }
        $problems = [];
        if (isset($schema['enum']) && is_array($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $problems[] = "{$at}: ".json_encode($value).' is not one of its values';
        }
        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $problems[] = "{$at}: is not ".json_encode($schema['const']);
        }
        if (is_string($value)) {
            $problems = [...$problems, ...$this->textProblems($value, $schema, $at)];
        } elseif (is_int($value) || is_float($value)) {
            $problems = [...$problems, ...$this->numberProblems($value, $schema, $at)];
        } elseif (is_array($value)) {
            $problems = [...$problems, ...$this->listProblems($value, $schema, $schemas, $at)];
        } elseif ($value instanceof \stdClass) {
            $problems = [...$problems, ...$this->objectProblems($value, $schema, $schemas, $at)];
        }

        return $problems;
    }

    /**
     * The schema type a value has.
     *
     * @param  \stdClass|array<mixed>|scalar|null  $value  The value.
     */
    private function typeOf(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) => 'array',
            default => 'object',
        };
    }

    /**
     * What is wrong with text.
     *
     * @param  string  $value  The text.
     * @param  array<string, mixed>  $schema  Its schema.
     * @param  string  $at  Where it is.
     * @return list<string>
     */
    private function textProblems(string $value, array $schema, string $at): array
    {
        $problems = [];
        $length = mb_strlen($value);
        if (isset($schema['minLength']) && $length < $schema['minLength']) {
            $problems[] = "{$at}: is shorter than {$schema['minLength']}";
        }
        if (isset($schema['maxLength']) && $length > $schema['maxLength']) {
            $problems[] = "{$at}: is longer than {$schema['maxLength']}";
        }
        $pattern = isset($schema['pattern']) ? (string) preg_replace('/\\\\u([0-9A-Fa-f]{4})/', '\\x{$1}', (string) $schema['pattern']) : null;
        if ($pattern !== null && preg_match('#'.str_replace('#', '\#', $pattern).'#uD', $value) !== 1) {
            $problems[] = "{$at}: does not keep the pattern {$schema['pattern']}";
        }
        $format = $schema['format'] ?? null;
        $valid = match ($format) {
            'date-time' => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value) === 1,
            'date' => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $day) === 1 && checkdate((int) $day[2], (int) $day[3], (int) $day[1]),
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            'uri' => filter_var($value, FILTER_VALIDATE_URL) !== false,
            default => true,
        };
        if (! $valid) {
            $problems[] = "{$at}: is not a {$format}";
        }

        return $problems;
    }

    /**
     * What is wrong with a number.
     *
     * @param  int|float  $value  The number.
     * @param  array<string, mixed>  $schema  Its schema.
     * @param  string  $at  Where it is.
     * @return list<string>
     */
    private function numberProblems(int|float $value, array $schema, string $at): array
    {
        $problems = [];
        if (isset($schema['minimum']) && $value < $schema['minimum']) {
            $problems[] = "{$at}: is less than {$schema['minimum']}";
        }
        if (isset($schema['maximum']) && $value > $schema['maximum']) {
            $problems[] = "{$at}: is more than {$schema['maximum']}";
        }

        return $problems;
    }

    /**
     * What is wrong with a list.
     *
     * @param  array<mixed>  $value  The list.
     * @param  array<string, mixed>  $schema  Its schema.
     * @param  array<string, array<string, mixed>>  $schemas  The named schemas.
     * @param  string  $at  Where it is.
     * @return list<string>
     */
    private function listProblems(array $value, array $schema, array $schemas, string $at): array
    {
        $problems = [];
        if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
            $problems[] = "{$at}: has fewer than {$schema['minItems']} items";
        }
        if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
            $problems[] = "{$at}: has more than {$schema['maxItems']} items";
        }
        if (($schema['uniqueItems'] ?? false) === true && count(array_unique(array_map('serialize', $value))) !== count($value)) {
            $problems[] = "{$at}: has an item twice";
        }
        if (isset($schema['items']) && is_array($schema['items'])) {
            /** @var array<string, mixed> $items */
            $items = $schema['items'];
            foreach (array_values($value) as $index => $item) {
                /** @var \stdClass|array<mixed>|scalar|null $item */
                $problems = [...$problems, ...$this->problems($item, $items, $schemas, "{$at}[{$index}]")];
            }
        }

        return $problems;
    }

    /**
     * What is wrong with an object.
     *
     * @param  \stdClass  $value  The object.
     * @param  array<string, mixed>  $schema  Its schema.
     * @param  array<string, array<string, mixed>>  $schemas  The named schemas.
     * @param  string  $at  Where it is.
     * @return list<string>
     */
    private function objectProblems(\stdClass $value, array $schema, array $schemas, string $at): array
    {
        $fields = get_object_vars($value);
        $problems = [];
        foreach (is_array($schema['required'] ?? null) ? $schema['required'] : [] as $name) {
            if (! array_key_exists((string) $name, $fields)) {
                $problems[] = "{$at}: has no {$name}";
            }
        }
        if (isset($schema['minProperties']) && count($fields) < $schema['minProperties']) {
            $problems[] = "{$at}: has fewer than {$schema['minProperties']} fields";
        }
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $additional = $schema['additionalProperties'] ?? true;
        foreach ($fields as $name => $field) {
            /** @var \stdClass|array<mixed>|scalar|null $field */
            $fieldSchema = $properties[$name] ?? null;
            if (is_array($fieldSchema)) {
                /** @var array<string, mixed> $fieldSchema */
                $problems = [...$problems, ...$this->problems($field, $fieldSchema, $schemas, "{$at}.{$name}")];
            } elseif ($additional === false) {
                $problems[] = "{$at}: has {$name}, which its schema does not declare";
            } elseif (is_array($additional)) {
                /** @var array<string, mixed> $additional */
                $problems = [...$problems, ...$this->problems($field, $additional, $schemas, "{$at}.{$name}")];
            }
        }

        return $problems;
    }
}
