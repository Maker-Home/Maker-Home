<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Access\AccessReason;
use App\Models\People\Person;
use App\Services\Access\AccessDecision;

/**
 * What the one decider is asked (docs/design.md ACC-1, ACC-12): may this person come in at this moment,
 * at a place that is in service or not. The person is the one a credential resolved to, or nobody where
 * it resolved to no one who stands. The place is the tool or the area the hardware that asked is located
 * at; hardware located nowhere asks at a place in service. A credential that is the person's and does
 * not work now, such as a badge's code too old, carries its reason, which the decider answers at the
 * first step of ACC-2. The question is asked of {@see AccessDecision} and nothing else.
 */
final readonly class AccessQuestion
{
    /**
     * @param  ?Person  $person  The person; null where the credential belongs to nobody on record.
     * @param  \DateTimeImmutable  $at  The moment asked about, which may be past or to come.
     * @param  bool  $inService  Whether the place asked about is in service: false while its tool or area is marked out of service.
     * @param  ?AccessReason  $credentialRefusal  Why the credential shown, though it is the person's, does
     *                                            not work now: a reason of a credential alone; null where it works.
     *
     * @throws \InvalidArgumentException When the reason is not one a credential gives by itself.
     */
    public function __construct(
        public ?Person $person,
        public \DateTimeImmutable $at,
        public bool $inService,
        public ?AccessReason $credentialRefusal = null,
    ) {
        if ($credentialRefusal !== null && ! $credentialRefusal->isOfCredential()) {
            throw new \InvalidArgumentException('A credential is refused by itself only for a reason of a credential.');
        }
    }
}
