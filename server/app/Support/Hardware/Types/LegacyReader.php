<?php

declare(strict_types=1);

namespace App\Support\Hardware\Types;

use App\Contracts\Hardware\HardwareTypeDefinition;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\HardwareLayout;
use App\Enums\Catalogue\Permission;
use App\Enums\Hardware\HardwareKeyDelivery;
use App\Enums\Hardware\HardwareLocationType;
use App\Enums\Hardware\HardwareSettingType;
use App\Support\Hardware\HardwareSetting;
use App\Support\HardwareReleases\ReleaseDetails;

/**
 * A reader in place at a door that cannot speak HTTPS (docs/design.md ACC-21, SEC-68, HW-17): legacy
 * hardware. It reads an access card and asks the access check over plain HTTP, while the setting allows it,
 * and is answered yes or no and nothing else. It is not secure, and it is kept only until it is replaced. It
 * draws no layout, so its key holds its type's own permissions alone, and its key is sent to it, since it has
 * no scanner (HW-4). Its settings are the pins of its lock, its two light lines and its exit button, the
 * level that switches each on, and how long a card opens the door; a pin is one the reader can drive, and no
 * two settings name the same pin.
 */
final readonly class LegacyReader implements HardwareTypeDefinition
{
    /** The pins a legacy reader can drive: two ranges, each from and to, both taken. */
    private const array PIN_RANGES = [[4, 9], [14, 19]];

    /** The levels that switch a line on. */
    private const array LEVELS = ['high', 'low'];

    /** The settings that name a pin, which no two may share. */
    private const array PINS = ['lockPin', 'greenLedPin', 'redLedPin', 'exitButtonPin'];

    /**
     * Its own permissions.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessAccessCheck];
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
        return [AccessCredentialType::AccessCard];
    }

    /**
     * What a piece may read.
     *
     * @return list<AccessCredentialType>
     */
    #[\Override]
    public function credentialTypes(): array
    {
        return [AccessCredentialType::AccessCard];
    }

    /**
     * Whether a piece may call over plain HTTP.
     */
    #[\Override]
    public function canUsePlainHttp(): bool
    {
        return true;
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
     * @return list<HardwareLayout>
     */
    #[\Override]
    public function layouts(): array
    {
        return [];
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
        return HardwareKeyDelivery::Sent;
    }

    /**
     * Its settings, in the order a form draws them.
     *
     * @return list<HardwareSetting>
     */
    #[\Override]
    public function settings(): array
    {
        return [
            new HardwareSetting('lockPin', HardwareSettingType::Integer, true, null, 'Lock pin', 'The pin that switches the lock. Find the pin that really drives the lock before setting it: a wrong pin can hold a door open.', ranges: self::PIN_RANGES),
            new HardwareSetting('lockOnLevel', HardwareSettingType::Choice, false, 'high', 'Lock opens on', 'The level that opens the lock.', choices: self::LEVELS),
            new HardwareSetting('greenLedPin', HardwareSettingType::Integer, true, null, 'Green light pin', 'The pin wired to the card reader\'s green light line. Leave it empty where that line is not wired, or shares the lock\'s pin.', ranges: self::PIN_RANGES),
            new HardwareSetting('greenLedOnLevel', HardwareSettingType::Choice, false, 'low', 'Green light on at', 'The level that switches the green light on.', choices: self::LEVELS),
            new HardwareSetting('redLedPin', HardwareSettingType::Integer, true, null, 'Red light pin', 'Leave it empty for most card readers. It works only with a card reader that takes a separate red light line, such as an HID reader ordered with two-line LED control. A standard HID reader runs its own red light and takes no notice of this line.', ranges: self::PIN_RANGES),
            new HardwareSetting('redLedOnLevel', HardwareSettingType::Choice, false, 'low', 'Red light on at', 'The level that switches the red light on. Used only where a red light pin is set.', choices: self::LEVELS),
            new HardwareSetting('exitButtonPin', HardwareSettingType::Integer, true, null, 'Exit button pin', 'The pin of the button that opens the door from inside, where there is one.', ranges: self::PIN_RANGES),
            new HardwareSetting('openSeconds', HardwareSettingType::Integer, false, 5, 'Open for (seconds)', 'How long a card opens the door.', ranges: [[1, 60]]),
        ];
    }

    /**
     * The faults across its settings: a pin named twice.
     *
     * @param  array<string, int|string|bool|null>  $values  Every setting's value, by name.
     * @return array<string, string>
     */
    #[\Override]
    public function settingFaults(array $values): array
    {
        $faults = [];
        $seen = [];
        foreach (self::PINS as $name) {
            $pin = $values[$name] ?? null;
            if ($pin === null) {
                continue;
            }
            if (isset($seen[$pin])) {
                $faults[$name] = 'This pin is set for another line already. Choose another pin.';
            }
            $seen[$pin] = true;
        }

        return $faults;
    }
}
