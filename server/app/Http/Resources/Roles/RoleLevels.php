<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Support\Permissions\AreaLevels;

/**
 * A role's level in each area, as the API gives it (docs/design.md PRM-3).
 */
final readonly class RoleLevels
{
    /**
     * @param  Level  $members  In members.
     * @param  Level  $money  In money.
     * @param  Level  $events  In events.
     * @param  Level  $certifications  In certifications.
     * @param  Level  $access  In access.
     * @param  Level  $messages  In messages.
     * @param  Level  $reports  In reports.
     * @param  Level  $system  In system.
     */
    public function __construct(
        public Level $members,
        public Level $money,
        public Level $events,
        public Level $certifications,
        public Level $access,
        public Level $messages,
        public Level $reports,
        public Level $system,
    ) {}

    /**
     * The answer for a role's levels.
     *
     * @param  AreaLevels  $levels  The levels.
     */
    public static function of(AreaLevels $levels): self
    {
        return new self(
            $levels->of(Area::Members),
            $levels->of(Area::Money),
            $levels->of(Area::Events),
            $levels->of(Area::Certifications),
            $levels->of(Area::Access),
            $levels->of(Area::Messages),
            $levels->of(Area::Reports),
            $levels->of(Area::System),
        );
    }
}
