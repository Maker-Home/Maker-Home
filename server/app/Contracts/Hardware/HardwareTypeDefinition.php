<?php

declare(strict_types=1);

namespace App\Contracts\Hardware;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\HardwareLayout;
use App\Enums\Catalogue\Permission;
use App\Enums\Hardware\HardwareKeyDelivery;
use App\Enums\Hardware\HardwareLocationType;
use App\Support\Hardware\HardwareSetting;
use App\Support\HardwareReleases\ReleaseDetails;

/**
 * The facts one type of hardware states (docs/design.md HW-2, D38): one class for each type, in
 * `app/Support/Hardware/Types/`, which the catalogue's enum, `HardwareType`, names case by case. What
 * follows from these facts, as the permissions a key is given or whether a piece holds a latch, is worked
 * out once, on the enum, for every type alike.
 */
interface HardwareTypeDefinition
{
    /**
     * The type's own permissions, what its device does (ACC-24).
     *
     * @return list<Permission>
     */
    public function permissions(): array;

    /**
     * The types of thing a piece of the type may be located at.
     *
     * @return list<HardwareLocationType>
     */
    public function locationTypes(): array;

    /**
     * Its pace: how often, in seconds, a piece is expected to call at least (HW-7).
     */
    public function pace(): int;

    /**
     * The types of credential a piece reads where it is added with none chosen (ACC-24).
     *
     * @return list<AccessCredentialType>
     */
    public function startingCredentialTypes(): array;

    /**
     * The types of credential a piece may read (ACC-24).
     *
     * @return list<AccessCredentialType> In the order of the cases.
     */
    public function credentialTypes(): array;

    /**
     * Whether a piece may call over plain HTTP while the setting allows it, which makes it legacy hardware (SEC-68).
     */
    public function canUsePlainHttp(): bool;

    /**
     * Whether a piece holds a latch: a door it keeps locked, or a machine it keeps switched off, which the
     * unlock by hand opens (HW-16) and a setting that names a door asks (HW-17).
     */
    public function hasLatch(): bool;

    /**
     * Whether a piece is pointed at one session, and its key holds what an instructor holds only there (HW-11).
     */
    public function isPointedAtSession(): bool;

    /**
     * The layouts a piece draws (HW-9); null for a type that states none, empty for one that draws none.
     *
     * @return ?list<HardwareLayout>
     */
    public function layouts(): ?array;

    /**
     * What a piece says of the releases it takes from the server (HW-15); null for a type that takes none.
     */
    public function releases(): ?ReleaseDetails;

    /**
     * How a piece is given its key at set-up (HW-4).
     */
    public function keyDelivery(): HardwareKeyDelivery;

    /**
     * The settings a piece takes (HW-17), in the order a form draws them; empty for a type that states none.
     *
     * @return list<HardwareSetting>
     */
    public function settings(): array;

    /**
     * The faults across a piece's settings, by the name of the setting each is about (HW-17): the rules of
     * the type that no one setting can hold. Each value is one its own setting takes.
     *
     * @param  array<string, int|string|bool|null>  $values  Every setting's value, by name, a secret as true where it is set.
     * @return array<string, string>
     */
    public function settingFaults(array $values): array;
}
