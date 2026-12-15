<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Enums\Catalogue\Permission;
use App\Enums\Hardware\HardwareState;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A check-in tablet, as a session's page lists it for pointing (docs/design.md HW-11): its name, whether it
 * reaches this session now and whether it is idle, and, to a caller who may see hardware, where it is
 * located and where it stands. It says nothing of another session a tablet reaches, only that it is not
 * idle.
 */
final readonly class CheckInTablet
{
    /**
     * @param  PublicId  $hardwareId  The tablet's id, as the hardware's.
     * @param  string  $name  What it is called.
     * @param  ?HardwareLocation  $location  Where it is located; null for nowhere. Left out for a caller who may not see hardware.
     * @param  ?HardwareState  $status  Where it stands, as the Hardware page reads it. Derived. Left out for a caller who may not see hardware.
     * @param  bool  $pointedHere  Whether it reaches this session now. Derived.
     * @param  bool  $available  Whether it is idle, reaching no session now, so it can be pointed here. Derived.
     */
    public function __construct(
        public PublicId $hardwareId,
        public string $name,
        #[ShownWith(Permission::AccessHardwareView)] public ?HardwareLocation $location,
        #[ShownWith(Permission::AccessHardwareView)] public ?HardwareState $status,
        public bool $pointedHere,
        public bool $available,
    ) {}
}
