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
 * A reader at a door or a tool (docs/design.md ACC-8, ACC-24): a person shows it a credential, and it asks the
 * access check whether to let them in or start the tool. It calls at least twice in its pace, so once a
 * minute; a change between reaches it by its hook (HW-7). It takes releases from the server (HW-15).
 */
final readonly class Reader implements HardwareTypeDefinition
{
    /**
     * Its own permissions.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessAccessCheck, Permission::AccessToolSessionEnd];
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
        return 120;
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
        return true;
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
     * @return ?list<HardwareLayout>
     */
    #[\Override]
    public function layouts(): ?array
    {
        return null;
    }

    /**
     * What its releases say.
     */
    #[\Override]
    public function releases(): ReleaseDetails
    {
        return new ReleaseDetails('makerhome-reader release', 'MAKERHOME READER RELEASE PUBLIC KEY');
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
