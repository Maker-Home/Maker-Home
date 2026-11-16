<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\System;

use App\Contracts\SettingsReader;
use App\Enums\System\OrganizationDetail;
use App\Http\Resources\System\Organization;
use App\Services\Settings\SettingsStore;
use App\Support\System\SystemSettings;

/**
 * Read what the organization calls itself (docs/design.md OPS-9, SEC-31, QUE-1): its name, time zone and
 * currency, which a frontend needs before anyone signs in, and which of those three nobody has set yet,
 * so that a client tells a placeholder from a name; the headline of its public home and the line under
 * it, which no view of a frontend holds; and the security contact, which the frontend publishes on its
 * own host as the server does on the back end's. All of it is settings, and none of it is in the code.
 */
final readonly class ReadOrganization
{
    /**
     * @param  SettingsReader  $settings  The settings.
     * @param  SettingsStore  $store  Which details have a value stored.
     */
    public function __construct(
        private SettingsReader $settings,
        private SettingsStore $store,
    ) {}

    /**
     * The organization, as its settings say.
     */
    public function __invoke(): Organization
    {
        $details = OrganizationDetail::cases();
        $stored = $this->store->storedOf(array_map(static fn (OrganizationDetail $detail): string => $detail->setting(), $details));

        return new Organization(
            $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE),
            $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY),
            SystemSettings::contactAddress($this->settings->text(SystemSettings::SECURITY_CONTACT)),
            $this->settings->text(SystemSettings::ORGANIZATION_HEADLINE),
            $this->settings->text(SystemSettings::ORGANIZATION_INTRODUCTION),
            array_values(array_filter($details, static fn (OrganizationDetail $detail): bool => ! in_array($detail->setting(), $stored, true))),
        );
    }
}
