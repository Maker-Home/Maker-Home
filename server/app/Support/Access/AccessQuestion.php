<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Support\Areas\AreaChain;

/**
 * What the one decider is asked (docs/design.md ACC-1, ACC-12, EVT-34, EVT-36): may this person come in
 * at this moment, at this place, which is in service or not, on the credential shown. The person is the
 * one a credential resolved to, or nobody where it resolved to no one who stands. The place is the tool
 * or the area the hardware that asked is located at; hardware located nowhere asks at no place, in
 * service. A tool is asked about free or in use: in use where it has an open session that the scan does
 * not belong to (ACC-9). A credential that is the person's and does not work now, such as a badge's code too old,
 * carries its reason, which the decider answers at the first step of ACC-2. The type of the credential,
 * with the row key of its record, says whether it was a session pass and which, since a pass is read by its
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
     * @param  ?int  $credentialKey  The row key of the credential's record, which a session pass always has; null where its type keeps none.
     * @param  Tool|Area|null  $place  Where the hardware that asked is located; null for nowhere.
     * @param  ?AreaChain  $chain  The place's areas as the asker read them already: a tool's area and every
     *                             area above it, empty for a tool in no area, or the area and every area
     *                             above it; null where the asker did not, when the decider reads it.
     * @param  bool  $inUse  Whether the tool asked about has an open session that this scan does not belong to.
     *
     * @throws \InvalidArgumentException When the reason is not one a credential gives by itself, or a session pass names no record.
     */
    public function __construct(
        public ?Person $person,
        public \DateTimeImmutable $at,
        public bool $inService,
        public ?AccessReason $credentialRefusal = null,
        public ?AccessCredentialType $credentialType = null,
        public ?int $credentialKey = null,
        public Tool|Area|null $place = null,
        public ?AreaChain $chain = null,
        public bool $inUse = false,
    ) {
        if ($credentialRefusal !== null && ! $credentialRefusal->isOfCredential()) {
            throw new \InvalidArgumentException('A credential is refused by itself only for a reason of a credential.');
        }
        if ($credentialType === AccessCredentialType::SessionPass && $credentialKey === null) {
            throw new \InvalidArgumentException('A session pass is asked about by its record.');
        }
    }

    /**
     * The question of a person at a place as a read sees it, acting on nothing: in service where no mark is
     * in force there, and a tool in use where its open session is another person's, the person's own
     * session asked about as free (ACC-9). A tool's `yours` and an ask of the access check build it here
     * alike (ACC-14), so both answer what the decider answers there.
     *
     * @param  ?Person  $person  The person; null where a credential asked about belongs to nobody on record.
     * @param  \DateTimeImmutable  $at  The moment asked about.
     * @param  Tool|Area|null  $place  The tool or the area; null for nowhere, in service.
     * @param  AreaChain  $chain  The place's areas: a tool's area and every area above it, empty for a tool
     *                            in no area or for nowhere, or the area and every area above it.
     * @param  ?int  $holder  The row key of the person whose session is open at the tool; null where none is, and at an area.
     * @param  ?AccessReason  $credentialRefusal  Why a credential shown does not work now; null where it works or none was shown.
     * @param  ?AccessCredentialType  $credentialType  The type of credential shown; null where none was.
     * @param  ?int  $credentialKey  The row key of the credential's record; null where its type keeps none.
     *
     * @throws \InvalidArgumentException As the constructor does.
     */
    public static function atPlace(?Person $person, \DateTimeImmutable $at, Tool|Area|null $place, AreaChain $chain, ?int $holder, ?AccessReason $credentialRefusal = null, ?AccessCredentialType $credentialType = null, ?int $credentialKey = null): self
    {
        return new self($person, $at, $place === null || $chain->markAt($place) === null, $credentialRefusal, $credentialType, $credentialKey, $place, $chain, $holder !== null && $holder !== $person?->id);
    }
}
