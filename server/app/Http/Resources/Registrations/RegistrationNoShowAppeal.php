<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\NoShows\NoShowAppealState;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The appeal of a no-show, as the registration gives it (EVT-22): its id, to read it whole,
 * and where it stands now.
 */
#[Example(['id' => 'Bs5kD8tL', 'state' => 'pending'])]
final readonly class RegistrationNoShowAppeal
{
    /**
     * @param  PublicId  $id  The appeal's id.
     * @param  NoShowAppealState  $state  Waiting, granted (the no-show excused or its block ended early), declined, or withdrawn (the no-show stopped counting otherwise).
     */
    public function __construct(
        public PublicId $id,
        public NoShowAppealState $state,
    ) {}
}
