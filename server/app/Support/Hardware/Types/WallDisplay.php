<?php

declare(strict_types=1);

namespace App\Support\Hardware\Types;

use App\Contracts\Hardware\HardwareTypeDefinition;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\HardwareLayout;
use App\Enums\Catalogue\Permission;
use App\Enums\Hardware\HardwareKeyDelivery;
use App\Enums\Hardware\HardwareLocationType;
use App\Support\Hardware\HardwareSetting;
use App\Support\HardwareReleases\ReleaseDetails;

/**
 * A screen on a TV that shows one screen, chosen on its record, to whoever stands near (docs/design.md HW-9,
 * HW-14): a layout its program draws, Sign an agreement drawn by the frontend, or a web page. It asks no access check, so what it reads is used by nothing, and it starts as a reader does.
 */
final readonly class WallDisplay implements HardwareTypeDefinition
{
    /**
     * Its own permissions.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [];
    }

    /**
     * Where a piece may be located.
     *
     * @return list<HardwareLocationType>
     */
    #[\Override]
    public function locationTypes(): array
    {
        return [HardwareLocationType::Tool, HardwareLocationType::Area];
    }

    /**
     * Its pace, in seconds.
     */
    #[\Override]
    public function pace(): int
    {
        return 60;
    }

    /**
     * What a new piece reads.
     *
     * @return list<AccessCredentialType>
     */
    #[\Override]
    public function startingCredentialTypes(): array
    {
        return AccessCredentialType::codes();
    }

    /**
     * What a piece may read.
     *
     * @return list<AccessCredentialType>
     */
    #[\Override]
    public function credentialTypes(): array
    {
        return AccessCredentialType::cases();
    }

    /**
     * Whether a piece may call over plain HTTP.
     */
    #[\Override]
    public function canUsePlainHttp(): bool
    {
        return false;
    }

    /**
     * Whether a piece holds a latch.
     */
    #[\Override]
    public function hasLatch(): bool
    {
        return false;
    }

    /**
     * Whether a piece is pointed at one session.
     */
    #[\Override]
    public function isPointedAtSession(): bool
    {
        return false;
    }

    /**
     * The layouts it draws.
     *
     * @return list<HardwareLayout>
     */
    #[\Override]
    public function layouts(): array
    {
        return [HardwareLayout::WhosHere, HardwareLayout::UpcomingSessions, HardwareLayout::WhosHereAndUpcomingSessions, HardwareLayout::SignAgreement];
    }

    /**
     * What its releases say.
     */
    #[\Override]
    public function releases(): ?ReleaseDetails
    {
        return null;
    }

    /**
     * How a piece is given its key.
     */
    #[\Override]
    public function keyDelivery(): HardwareKeyDelivery
    {
        return HardwareKeyDelivery::Scanned;
    }

    /**
     * Its settings, in the order a form draws them.
     *
     * @return list<HardwareSetting>
     */
    #[\Override]
    public function settings(): array
    {
        return [];
    }

    /**
     * The faults across its settings.
     *
     * @param  array<string, int|string|bool|null>  $values  Every setting's value, by name.
     * @return array<string, string>
     */
    #[\Override]
    public function settingFaults(array $values): array
    {
        return [];
    }
}
