<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\NoShows\NoShowAppealStatus;
use App\Support\PublicId;

/**
 * The appeal of a no-show, as the registration gives it (docs/design.md EVT-22): its id, to read it whole,
 * and where it stands now.
 */
final readonly class RegistrationNoShowAppeal
{
    /**
     * @param  PublicId  $id  The appeal's id.
     * @param  NoShowAppealStatus  $status  Waiting, granted (the no-show excused or its block ended early), declined, or withdrawn (the no-show stopped counting otherwise).
     */
    public function __construct(
        public PublicId $id,
        public NoShowAppealStatus $status,
    ) {}
}
