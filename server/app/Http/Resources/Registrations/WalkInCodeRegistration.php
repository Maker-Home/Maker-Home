<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A registration made with a walk-in code (EVT-40): its id, and the person on the
 * roster by it.
 */
#[Example(['id' => 'Bs5kD8tL'])]
final readonly class WalkInCodeRegistration
{
    /**
     * @param  PublicId  $id  The registration's id.
     * @param  Reference  $person  The person registered, as the roster names them.
     */
    public function __construct(
        public PublicId $id,
        #[References('person')] public Reference $person,
    ) {}
}
