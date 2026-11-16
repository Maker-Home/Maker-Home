<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Enums\ActorType;
use App\Support\PublicId;

/**
 * Who did what an audit entry records (docs/design.md AUD-1, AUD-4, AUD-5, OPS-31).
 */
final readonly class AuditActor
{
    /**
     * @param  ActorType  $type  A person, a key, the system or the command line.
     * @param  ?PublicId  $personId  The person acting, when one did.
     * @param  ?PublicId  $integrationKeyId  The integration key acting, when one did.
     * @param  ?PublicId  $forPersonId  The person a write from the command line was made for (OPS-31), the person who scheduled a job (AUD-4), or the person a hand-over was for (AUD-5).
     * @param  ?string  $cause  What caused something the system did by itself (AUD-4).
     */
    public function __construct(
        public ActorType $type,
        public ?PublicId $personId,
        public ?PublicId $integrationKeyId,
        public ?PublicId $forPersonId,
        public ?string $cause,
    ) {}
}
