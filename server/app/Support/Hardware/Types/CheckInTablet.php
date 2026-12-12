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
 * A check-in tablet left at a class's room or at an entrance (docs/design.md HW-11, HW-12, EVT-9): an
 * instructor points it at their own class, and until the class's window ends its key checks people in there
 * by a scan or a typed name. Pointed or not, its key makes a signature request for the person who shows a
 * badge or a class pass. It never reads the roster or takes attendance.
 */
final readonly class CheckInTablet implements HardwareTypeDefinition
{
    /**
     * Its own permissions.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsCheckInSignatureRequestCreate, Permission::EventsSignatureRequestCreate];
    }

    /**
     * Where a piece may be located.
     *
     * @return list<HardwareLocationType>
     */
    #[\Override]
    public function locationTypes(): array
    {
        return [HardwareLocationType::Area];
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
     * Whether a piece is pointed at one event.
     */
    #[\Override]
    public function isPointedAtEvent(): bool
    {
        return true;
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
