<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;

/**
 * What the one decider is asked (docs/design.md ACC-1, ACC-12, EVT-34, EVT-36): may this person come in
 * at this moment, at this place, which is in service or not, on the credential shown. The person is the
 * one a credential resolved to, or nobody where it resolved to no one who stands. The place is the tool
 * or the area the hardware that asked is located at; hardware located nowhere asks at no place, in
 * service. A credential that is the person's and does not work now, such as a badge's code too old,
 * carries its reason, which the decider answers at the first step of ACC-2. The type of the credential,
 * with the row key of its record, says whether it was a class pass and which, since a pass is read by its
 * own registration and nothing else of the person. The question is asked of {@see AccessDecision} and
 * nothing else.
 */
final readonly class AccessQuestion
{
    /**
     * @param  ?Person  $person  The person; null where the credential belongs to nobody on record.
     * @param  \DateTimeImmutable  $at  The moment asked about, which may be past or to come.
     * @param  bool  $inService  Whether the place asked about is in service: false while its tool or area is marked out of service.
     * @param  ?AccessReason  $credentialRefusal  Why the credential shown, though it is the person's, does
     *                                            not work now: a reason of a credential alone; null where it works.
     * @param  ?AccessCredentialType  $credentialType  The type of credential shown; null where none is named.
     * @param  ?int  $credentialKey  The row key of the credential's record, which a class pass always has; null where its type keeps none.
     * @param  Tool|Area|null  $place  Where the hardware that asked is located; null for nowhere.
     * @param  bool  $outsideDoor  Whether the place is an area whose door is an outside door: the way
     *                             into the outermost area that has a reader (D122, D285); false at a tool and nowhere.
     *
     * @throws \InvalidArgumentException When the reason is not one a credential gives by itself, or a class pass names no record.
     */
    public function __construct(
        public ?Person $person,
        public \DateTimeImmutable $at,
        public bool $inService,
        public ?AccessReason $credentialRefusal = null,
        public ?AccessCredentialType $credentialType = null,
        public ?int $credentialKey = null,
        public Tool|Area|null $place = null,
        public bool $outsideDoor = false,
    ) {
        if ($credentialRefusal !== null && ! $credentialRefusal->isOfCredential()) {
            throw new \InvalidArgumentException('A credential is refused by itself only for a reason of a credential.');
        }
        if ($outsideDoor && ! $place instanceof Area) {
            throw new \InvalidArgumentException('Only an area has an outside door.');
        }
        if ($credentialType === AccessCredentialType::ClassPass && $credentialKey === null) {
            throw new \InvalidArgumentException('A class pass is asked about by its record.');
        }
    }
}
