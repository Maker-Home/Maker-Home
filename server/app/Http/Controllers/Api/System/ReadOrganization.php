<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\System;

use App\Contracts\SettingsReader;
use App\Http\Resources\System\Organization;
use App\Support\System\SystemSettings;

/**
 * Read what the organization calls itself (docs/design.md OPS-9, SEC-31): its name, time zone and
 * currency, which a frontend needs before anyone signs in, the headline of its public home and the line
 * under it, which no view of a frontend holds, and the security contact, which the frontend
 * publishes on its own host as the server does on the back end's. All of it is settings, and none of it
 * is in the code.
 */
final readonly class ReadOrganization
{
    /**
     * @param  SettingsReader  $settings  The settings.
     */
    public function __construct(private SettingsReader $settings) {}

    /**
     * The organization, as its settings say.
     */
    public function __invoke(): Organization
    {
        return new Organization(
            $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE),
            $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY),
            SystemSettings::contactAddress($this->settings->text(SystemSettings::SECURITY_CONTACT)),
            $this->settings->text(SystemSettings::ORGANIZATION_HEADLINE),
            $this->settings->text(SystemSettings::ORGANIZATION_INTRODUCTION),
        );
    }
}
