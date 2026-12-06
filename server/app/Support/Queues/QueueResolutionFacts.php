<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;

/**
 * Who resolved an item of a queue that counts repeats, and when (docs/design.md QUE-2): a person, or an
 * integration key that called alone.
 */
final readonly class QueueResolutionFacts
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
