<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;

/**
 * Who resolved a task of a task list that counts repeats, and when (docs/design.md QUE-2): a person, or an
 * integration key that called alone.
 */
final readonly class TaskResolutionDetails
{
    /**
     * @param  ?Person  $person  The person who resolved it; null where a key did.
     * @param  ?IntegrationKey  $key  The key that resolved it; null where a person did.
     * @param  \DateTimeImmutable  $at  When.
     */
    public function __construct(
        public ?Person $person,
        public ?IntegrationKey $key,
        public \DateTimeImmutable $at,
    ) {}
}
