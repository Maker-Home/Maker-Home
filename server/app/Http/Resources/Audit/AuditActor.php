<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Enums\ActorType;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * Who did what an audit entry records (AUD-1, AUD-4, AUD-5, AUD-7, OPS-31): each person and key as a
 * reference, its id with its name as the record stands when the trail is read (API-4). A person or key the entry
 * names that is not on file is still given, with its id's text as its name, so the id is never lost.
 */
#[Example(['type' => 'person', 'cause' => null])]
final readonly class AuditActor
{
    /**
     * @param  ActorType  $type  A person, a key, the system or the command line.
     * @param  ?Reference  $person  The person acting, when one did.
     * @param  ?Reference  $integrationKey  The integration key acting, when one did.
     * @param  ?Reference  $forPerson  The person a write from the command line was made for (OPS-31), the person who scheduled a job (AUD-4), or the person a hand-over was for (AUD-5).
     * @param  ?string  $cause  What caused something the system did by itself (AUD-4).
     */
    public function __construct(
        public ActorType $type,
        #[References('person')] public ?Reference $person,
        #[References('integrationKey')] public ?Reference $integrationKey,
        #[References('person')] public ?Reference $forPerson,
        public ?string $cause,
    ) {}
}
