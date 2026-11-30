<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Enums\Hardware\HardwareSettingType;

/**
 * The settings a legacy reader states for its pieces (docs/design.md HW-17, SEC-68): the pins of its lock,
 * its two light lines and its exit button, the level that switches each on, how long a card opens the
 * door, and the card system it asks beside this server until a moment. A pin is one of those the reader can
 * drive, and no two settings name the same pin. The card system's address is taken only with its door id
 * and the moment it stops being asked.
 */
final readonly class LegacyReaderSettings
{
    /** The pins a legacy reader can drive: two ranges, each from and to, both taken. */
    private const array PIN_RANGES = [[4, 9], [14, 19]];

    /** The levels that switch a line on. */
    private const array LEVELS = ['high', 'low'];

    /**
     * The card system's address: `http://`, a host of letters, digits, dots and hyphens, a port where one is
     * given, and a path of the plain characters of a path, and nothing else, so no user, password, query or
     * fragment, and printable ASCII alone, each character one byte.
     */
    private const string ADDRESS = '^http://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._/-]*)?$';

    /** The settings that name a pin, which no two may share. */
    private const array PINS = ['lockPin', 'greenLedPin', 'redLedPin', 'exitButtonPin'];

    /**
     * The list, in the order a form draws it.
     *
     * @return list<HardwareSetting>
     */
    public static function list(): array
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
            new HardwareSetting('cardSystemUrl', HardwareSettingType::Text, true, null, 'Old card system address', 'For the move from the old card system. Until the moment below, the reader asks the old card system as well as this server, and opens the door where either says yes. This is the old system\'s page, such as http://192.0.2.1/lock/index.php. Leave these three empty to ask this server alone. It is not secret: whoever may view hardware reads it, and it crosses the network in the clear.', maxLength: 63, pattern: self::ADDRESS, format: 'an address that begins http://, with a host, a port and a path at most, and no user, password, query or fragment, at most 63 characters'),
            new HardwareSetting('cardSystemDoorId', HardwareSettingType::Text, true, null, 'Old card system door id', 'What the old card system calls this door.', maxLength: 15, pattern: '^[A-Za-z0-9]+$', format: 'at most 15 letters and digits'),
            new HardwareSetting('cardSystemUntil', HardwareSettingType::Moment, true, null, 'Ask the old card system until', 'After this moment the reader asks this server alone, and the old card system is never asked again.'),
        ];
    }

    /**
     * The faults across settings, by the name of the setting each is about: a pin named twice, and the card
     * system's address without its door id or its end. Each value is one its own setting takes.
     *
     * @param  array<string, int|string|null>  $values  Every setting's value, by name.
     * @return array<string, string>
     */
    public static function faults(array $values): array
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
        if (($values['cardSystemUrl'] ?? null) !== null) {
            foreach (['cardSystemDoorId', 'cardSystemUntil'] as $name) {
                if (($values[$name] ?? null) === null) {
                    $faults[$name] = 'Set this too, since the card system\'s address is set.';
                }
            }
        }

        return $faults;
    }
}
