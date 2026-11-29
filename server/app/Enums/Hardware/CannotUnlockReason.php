<?php

declare(strict_types=1);

namespace App\Enums\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Models\Hardware\Hardware;

/**
 * Why a piece of hardware cannot be unlocked by hand now (docs/design.md HW-16), worked out by the server
 * once, so the refusal of an unlock and the choices a form draws disabled both read it. The first that
 * fits is the reason, in the order of the cases.
 */
enum CannotUnlockReason: string
{
    /** Its type holds no latch: its key does not ask the access check. */
    case NoLatch = 'noLatch';

    /** It has never been set up. */
    case NotSetUp = 'notSetUp';

    /** No key tied to it works, or it is retired. */
    case Revoked = 'revoked';

    /** It is located nowhere. */
    case NoLocation = 'noLocation';

    /** The tool or area it is located at, or an area above that, is marked out of service. */
    case OutOfService = 'outOfService';

    /** It is in a demonstration. */
    case InDemonstration = 'inDemonstration';

    /** It has not been heard from within its key's pace, so a press would open nothing until later, with nobody watching. */
    case Offline = 'offline';

    /**
     * The reason a piece cannot be unlocked now; null where it can.
     *
     * @param  Hardware  $hardware  The piece.
     * @param  HardwareType  $type  Its type.
     * @param  HardwareState  $state  Where it stands now.
     * @param  bool  $inService  Whether its place is in service now.
     * @param  \DateTimeInterface  $now  The moment.
     *
     * @throws \InvalidArgumentException When its demonstration holds what no setting of it writes.
     */
    public static function of(Hardware $hardware, HardwareType $type, HardwareState $state, bool $inService, \DateTimeInterface $now): ?self
    {
        return match (true) {
            ! $type->asksTheAccessCheck() => self::NoLatch,
            $state === HardwareState::NotSetUp => self::NotSetUp,
            $state === HardwareState::Revoked, $state === HardwareState::Retired => self::Revoked,
            $hardware->tool_id === null && $hardware->area_id === null => self::NoLocation,
            ! $inService => self::OutOfService,
            $hardware->demonstrationAt($now) !== null => self::InDemonstration,
            $state === HardwareState::Offline => self::Offline,
            default => null,
        };
    }

    /**
     * The words of the refusal of an unlock for this reason, to the person who pressed it.
     */
    public function words(): string
    {
        return match ($this) {
            self::NoLatch => 'This hardware has no lock to open.',
            self::NotSetUp => 'You can\'t unlock this hardware until it is set up.',
            self::Revoked => 'You can\'t unlock this hardware while its key is revoked. Set it up again first.',
            self::NoLocation => 'You can\'t unlock this hardware until it is located at a door or a tool.',
            self::OutOfService => 'You can\'t unlock this hardware while its place is out of service.',
            self::InDemonstration => 'You can\'t unlock this hardware during a demonstration. End the demonstration first.',
            self::Offline => 'You can\'t unlock this hardware while it is offline. Try again once it is back online.',
        };
    }
}
