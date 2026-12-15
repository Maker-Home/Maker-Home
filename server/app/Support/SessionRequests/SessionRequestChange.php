<?php

declare(strict_types=1);

namespace App\Support\SessionRequests;

use App\Enums\SessionRequests\TimeOfDay;
use App\Enums\SessionRequests\Weekday;
use App\Models\Areas\Area;

/**
 * A change of a session request (docs/design.md EVT-17): each field null where it was not sent.
 */
final readonly class SessionRequestChange
{
    /**
     * @param  ?list<Weekday>  $weekdays  The days that suit, whole; empty for any; null to leave them.
     * @param  ?list<TimeOfDay>  $timesOfDay  The times that suit, whole; empty for any; null to leave them.
     * @param  ?string  $programId  The public id of the program a suggestion is put under; null to leave it.
     * @param  bool  $areaSent  Whether an area was sent, or null to name none.
     * @param  ?Area  $area  The area a suggestion is to name; null for none, or where none was sent.
     * @param  bool  $areaUnknown  Whether an area was named that no area on record is.
     */
    public function __construct(
        public ?array $weekdays,
        public ?array $timesOfDay,
        public ?string $programId,
        public bool $areaSent = false,
        public ?Area $area = null,
        public bool $areaUnknown = false,
    ) {}
}
