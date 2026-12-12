<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\ShapedPathRecordResource;

/**
 * The shapes one record is given in, in the fixed order the check of a write's `If-Match` tries them
 * (docs/design.md API-26, {@see ShapedPathRecordResource}): each built only when it is reached.
 */
final readonly class RecordShapes
{
    /**
     * @param  non-empty-list<RecordShape>  $shapes  The shapes, in the order they are tried.
     */
    public function __construct(public array $shapes) {}

    /**
     * The shapes whose tag carries one mark, in their order.
     *
     * @param  bool  $row  True for the shapes that are rows of a list, false for the reads.
     * @return list<RecordShape>
     */
    public function marked(bool $row): array
    {
        return array_values(array_filter($this->shapes, static fn (RecordShape $shape): bool => $shape->row === $row));
    }
}
