<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Hardware\HardwareLocationType;

/**
 * What an access rule is asked about (docs/design.md INT-10): public ids alone, never a model, so a rule
 * reads nothing of the core's records it is not handed.
 */
final readonly class AccessRuleRequest
{
    /**
     * @param  string  $personId  The public id of the person asking to be let in.
     * @param  ?HardwareLocationType  $placeType  The type of the place, a tool or an area; null for nowhere.
     * @param  ?string  $placeId  The public id of the place; null for nowhere.
     * @param  list<string>  $areaIds  The public ids of the areas of the place's chain, nearest first.
     * @param  \DateTimeImmutable  $at  The moment, in UTC.
     * @param  ?AccessCredentialType  $credentialType  The type of credential shown; null where none was.
     *
     * @throws \InvalidArgumentException When the place has a type and no id or an id and no type, or the moment is not in UTC.
     */
    public function __construct(
        public string $personId,
        public ?HardwareLocationType $placeType,
        public ?string $placeId,
        public array $areaIds,
        public \DateTimeImmutable $at,
        public ?AccessCredentialType $credentialType,
    ) {
        if (($placeType === null) !== ($placeId === null)) {
            throw new \InvalidArgumentException('A place is named by its type and its id together, or not at all.');
        }
        if ($at->getOffset() !== 0) {
            throw new \InvalidArgumentException('The moment of an access rule\'s request is given in UTC.');
        }
    }
}
