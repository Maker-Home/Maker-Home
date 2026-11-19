<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Services\IntegrationKeys\KeyColumns;
use Carbon\CarbonImmutable;

/**
 * A record that can be marked out of service (docs/design.md ACC-12, R598): a tool or an area. A mark is
 * the reason given, the moment it was made and who made it, kept in three columns that are all set or
 * all null. Every access check from hardware located there is refused while it stands.
 *
 * @property ?string $out_of_service_reason The reason given with the mark, one line; null while in service.
 * @property ?CarbonImmutable $out_of_service_since When the mark was made; null while in service.
 * @property ?int $out_of_service_by_person_id Who made it; null while in service, or where nobody on record did, or a key did.
 * @property ?int $out_of_service_by_integration_key_id The integration key that made it, where a key called alone; null otherwise.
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
     * @param  array<string, ?int>  $by  The columns that keep who marks it, where no mark stands, as
     *                                   {@see KeyColumns::columns()} gives them for `out_of_service`.
     */
    public function markOutOfService(string $reason, CarbonImmutable $now, array $by): void
    {
        if ($this->inService()) {
            $this->out_of_service_since = $now;
            foreach ($by as $column => $value) {
                $this->setAttribute($column, $value);
            }
        }
        $this->out_of_service_reason = $reason;
    }

    /**
     * Lift the mark, returning it to service.
     *
     * @param  array<string, ?int>  $nobody  The columns that keep who marked it, each null, as
     *                                       {@see KeyColumns::columns()} gives them for the system.
     */
    public function returnToService(array $nobody): void
    {
        $this->out_of_service_reason = null;
        $this->out_of_service_since = null;
        foreach ($nobody as $column => $value) {
            $this->setAttribute($column, $value);
        }
    }
}
