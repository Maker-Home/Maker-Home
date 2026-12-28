<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\ImportSourceAbility;

/**
 * The call of {@see ImportSourceAbility::LinksRecords} (MIG-3, INT-4): the address of a record in the outside
 * system's own admin screens, composed from the plugin's settings and its own store alone, with no call to the
 * outside system, so a run's page can link each line to its record at the source.
 */
interface ImportRecordLinks
{
    /**
     * The address of one record in the outside system's admin screens.
     *
     * @param  string  $type  The line's type as an import run lists it: an import type's value, or one of the
     *                        run's own, `registrations`, `refunds`, `households`, `groups`, `plans`, `programs`
     *                        and `legacySubscriptions`.
     * @param  string  $externalId  The source's own id for the record, as the line gives it.
     * @return ?string A full `https` address of at most 500 characters; null for a type it gives no address of,
     *                 an id it cannot address, or while it does not know where its admin screens are.
     */
    public function recordUrl(string $type, string $externalId): ?string;
}
