<?php

declare(strict_types=1);

namespace App\Http\Resources\NoShows;

use App\Enums\NoShows\RegistrationBlockState;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The block from registering that a no-show called for, as a person's history of no-shows gives it
 * (EVT-21): its id, to read it whole, and where it stands now.
 */
#[Example(['id' => 'Bs5kD8tL', 'state' => 'pending'])]
final readonly class PersonNoShowBlock
{
    /**
     * @param  PublicId  $id  The block's id.
     * @param  RegistrationBlockState  $state  Waiting, declined, withdrawn, active (approved and holding now) or ended (approved and over).
     */
    public function __construct(
        public PublicId $id,
        public RegistrationBlockState $state,
    ) {}
}
