<?php

declare(strict_types=1);

namespace App\Support\NoShows;

use App\Enums\NoShows\NoShowAppealStatus;
use App\Models\NoShows\NoShowAppeal;

/**
 * Where a no-show stands for an appeal (docs/design.md EVT-22), worked out and never stored (P6): until
 * when it may be appealed, the last day of that written for a person, and the appeal on file with its
 * status.
 */
final readonly class NoShowAppealStanding
{
    /**
     * @param  ?\DateTimeImmutable  $closesAt  When appeals of it close: the start of the organization's day after the last day to appeal; null while the appeals' records are not there yet.
     * @param  ?string  $lastDay  The last day to appeal, written for a person ("Friday, December 18"); null where `closesAt` is.
     * @param  ?NoShowAppeal  $appeal  The appeal on file; null for none.
     * @param  ?NoShowAppealStatus  $status  The appeal's status; null where there is none.
     */
    public function __construct(
        public ?\DateTimeImmutable $closesAt,
        public ?string $lastDay,
        public ?NoShowAppeal $appeal,
        public ?NoShowAppealStatus $status,
    ) {}
}
