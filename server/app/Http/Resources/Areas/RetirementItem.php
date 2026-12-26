<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * One record that retiring an area would move, as the preview names it (ACC-29): its id and
 * its name, given only where the caller may read the record.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'CNC router'])]
final readonly class RetirementItem
{
    /**
     * @param  PublicId  $id  The record's id.
     * @param  string  $name  Its name, or a session's or a program's title.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}
}
