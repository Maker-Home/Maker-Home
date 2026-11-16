<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Carbon\CarbonImmutable;

/**
 * A record that can be marked out of service (docs/design.md ACC-12, R598): a tool or an area. A mark is
 * the reason given, the moment it was made and who made it, kept in three columns that are all set or
 * all null. Every access check from hardware located there is refused while it stands.
 *
 * @property ?string $out_of_service_reason The reason given with the mark, one line; null while in service.
 * @property ?CarbonImmutable $out_of_service_since When the mark was made; null while in service.
 * @property ?int $out_of_service_by_person_id Who made it; null while in service, or where nobody on record did.
 */
trait HasOutOfServiceMark
{
    /**
     * Whether it is in service: no mark stands.
     */
    public function inService(): bool
    {
        return $this->out_of_service_since === null;
    }

    /**
     * Mark it out of service, or give a standing mark a new reason, keeping when it was made and by whom.
     *
     * @param  string  $reason  The reason, one line of 1 to 200 characters.
     * @param  CarbonImmutable  $now  The moment, where no mark stands.
     * @param  ?int  $byPersonId  Who marks it, where no mark stands.
     */
    public function markOutOfService(string $reason, CarbonImmutable $now, ?int $byPersonId): void
    {
        if ($this->inService()) {
            $this->out_of_service_since = $now;
            $this->out_of_service_by_person_id = $byPersonId;
        }
        $this->out_of_service_reason = $reason;
    }

    /**
     * Lift the mark, returning it to service.
     */
    public function returnToService(): void
    {
        $this->out_of_service_reason = null;
        $this->out_of_service_since = null;
        $this->out_of_service_by_person_id = null;
    }
}
