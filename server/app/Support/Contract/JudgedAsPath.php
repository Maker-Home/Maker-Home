<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * A field of a request whose record the operation needs judged as a record of its path is judged, by the
 * operation's own permission, limits and relationships (docs/design.md API-1, PRM-15), beside being found: the
 * step that resolves the input's ids asks it, and answers a record the caller may not reach as it answers an
 * id of none, `unknownReference` on the field.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class JudgedAsPath
{
    /**
     * @param  string  $field  The field, by its full path: `personId`.
     * @param  bool  $aboutPerson  Whether the operation is about the person it names, whom the caller must also reach.
     */
    public function __construct(
        public string $field,
        public bool $aboutPerson = false,
    ) {}
}
