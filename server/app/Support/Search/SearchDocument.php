<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Contracts\Search\SearchEngine;

/**
 * One document of a search collection, as the core writes it (docs/design.md ADM-13, P6): the id of the
 * record it is the copy of, and a value for some of the collection's fields, each text, a list of text,
 * a whole number or yes or no. It holds recorded facts only, never a derived one. Whether each value is of
 * its field's type is the engine's to check, and a document whose values are not is refused by the write
 * and named ({@see SearchEngine::write()}).
 */
final readonly class SearchDocument
{
    /** The most characters an id has. */
    public const int ID_MAX_LENGTH = 128;

    /**
     * @param  string  $id  The record's public id, the document's id.
     * @param  array<string, string|int|bool|list<string>>  $fields  A value for each field it has, by name.
     *
     * @throws \InvalidArgumentException When the id is empty, too long or not plain.
     */
    public function __construct(
        public string $id,
        public array $fields,
    ) {
        if (preg_match('/^[A-Za-z0-9_-]{1,'.self::ID_MAX_LENGTH.'}\z/', $id) !== 1) {
            throw new \InvalidArgumentException('A document\'s id is the plain public id of its record.');
        }
    }

    /**
     * The digest of the document: its id and its values, in the order of their names, so the same document
     * has the same digest whatever order its values were given in. The engine keeps it with the document,
     * and {@see SearchEngine::list()} gives it back, so the core can tell a document that differs from
     * the one it would write.
     */
    public function digest(): string
    {
        $fields = $this->fields;
        ksort($fields, SORT_STRING);

        return hash('sha256', json_encode([$this->id, $fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
