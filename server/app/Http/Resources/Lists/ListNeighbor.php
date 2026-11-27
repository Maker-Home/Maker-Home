<?php

declare(strict_types=1);

namespace App\Http\Resources\Lists;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A record beside another in a list (docs/design.md ADM-1, R526): its id, and its name as the list shows
 * it. It is given only where the caller may be given the record.
 */
#[Example(['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'name' => 'Example Person'])]
final readonly class ListNeighbor
{
    /**
     * @param  PublicId  $id  The record's id.
     * @param  string  $name  What the list calls it: a person's name, the name of a membership's holder, an event's title, a course's name or an invoice's short reference.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}
}
