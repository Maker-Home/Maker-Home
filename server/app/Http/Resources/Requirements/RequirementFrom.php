<?php

declare(strict_types=1);

namespace App\Http\Resources\Requirements;

use App\Enums\Requirements\RequirementHolderType;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * What a requirement asked of a person comes from (CERT-15): the type of its holder, its id and
 * its name.
 */
#[Example(['type' => 'certification', 'id' => 'Bs5kD8tL', 'name' => 'CNC router'])]
final readonly class RequirementFrom
{
    /**
     * @param  RequirementHolderType  $type  What holds the requirement.
     * @param  PublicId  $id  The holder's id.
     * @param  string  $name  The holder's name.
     */
    public function __construct(
        public RequirementHolderType $type,
        public PublicId $id,
        public string $name,
    ) {}
}
