<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Models\People\Person;
use App\Services\Access\AccessDecision;

/**
 * What the one decider is asked (docs/design.md ACC-1): may this person come in at this moment. The
 * person is the one a credential resolved to, or nobody where it resolved to no one who stands. What is
 * guarded joins the question when devices and areas are built, and the question is asked of
 * {@see AccessDecision} and nothing else.
 */
final readonly class AccessQuestion
{
    /**
     * @param  ?Person  $person  The person; null where the credential belongs to nobody on record.
     * @param  \DateTimeImmutable  $at  The moment asked about, which may be past or to come.
     */
    public function __construct(
        public ?Person $person,
        public \DateTimeImmutable $at,
    ) {}
}
