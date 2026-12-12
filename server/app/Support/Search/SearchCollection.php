<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Contracts\Search\SearchEngine;

/**
 * A collection of a search engine, as the core declares it (docs/design.md ADM-13): its name and its
 * fields. The engine's copy of it holds exactly these fields; {@see SearchEngine::configure()} makes it so.
 * The name is the core's and is plain; the engine's code may write it under a prefix of its own.
 */
final readonly class SearchCollection
{
    /** The pattern a collection's name keeps: lowerCamelCase. */
    public const string NAME_PATTERN = '/^[a-z][A-Za-z0-9]{0,63}\z/';

    /** @var array<string, SearchField> The fields, by name, in the order declared. */
    public array $fields;

    /**
     * @param  string  $name  Its name, lowerCamelCase.
     * @param  list<SearchField>  $fields  Its fields, each name once; `id` is no field's name, since every
     *                                     document has its id apart.
     *
     * @throws \InvalidArgumentException When the name breaks its pattern, there is no field, a name is
     *                                   given twice, or a field is named `id`.
     */
    public function __construct(
        public string $name,
        array $fields,
    ) {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException("A search collection's name is lowerCamelCase: {$name}.");
        }
        if ($fields === []) {
            throw new \InvalidArgumentException("The collection {$name} declares no field.");
        }
        $byName = [];
        foreach ($fields as $field) {
            if ($field->name === 'id' || isset($byName[$field->name])) {
                throw new \InvalidArgumentException("The collection {$name} names the field {$field->name} twice, or names a field id.");
            }
            $byName[$field->name] = $field;
        }
        $this->fields = $byName;
    }

    /**
     * A field, by name; null for one it does not declare.
     *
     * @param  string  $name  The field's name.
     */
    public function field(string $name): ?SearchField
    {
        return $this->fields[$name] ?? null;
    }

    /**
     * A digest of the fields as declared, which changes exactly when the declaration does: the engine may
     * keep it with the collection to tell whether a collection it holds is the one declared.
     */
    public function fieldsDigest(): string
    {
        $declared = [];
        foreach ($this->fields as $field) {
            $declared[] = [$field->name, $field->type->value, $field->searched, $field->forgivesTypos, $field->condition];
        }

        return hash('sha256', json_encode($declared, JSON_THROW_ON_ERROR));
    }
}
