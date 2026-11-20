<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Hardware\HardwareLocationType;

/**
 * The types of hardware (docs/design.md D38, ACC-24, SEC-60): the catalogue `x-catalogues.hardwareTypes`.
 *
 * Hardware is what the organization attaches or places, and each piece is of one type. A type is the one
 * place its facts are said: its shape, which is the permissions its key holds and no other; the types of
 * thing it may be located at; the types of credential a new piece reads; its pace, how often it is expected to call at least; and that it works
 * only from the building's own network. An operation never names a type, so a type added here is served by every operation as it is.
 */
enum HardwareType: string
{
    /**
     * A reader at a door or a tool: a person shows it a credential, and it asks the access check whether
     * to let them in or start the tool (ACC-8, ACC-24).
     */
    case Reader = 'reader';

    /**
     * A screen that shows who is in the building (HW-10, SEC-67): a browser on a frontend's page, whose
     * key reads the roster and nothing else.
     */
    case WhosHereScreen = 'whosHereScreen';

    /**
     * A check-in tablet left at a class's room (HW-11, EVT-9): an instructor points it at their own class,
     * and until the class's window ends its key checks people in there by a scan or a typed name, and makes
     * a waiver request at check-in. It never reads the roster or takes attendance.
     */
    case CheckInTablet = 'checkInTablet';

    /**
     * The permissions a key of this type holds, and the only ones it holds, whoever set it up: its fixed
     * shape (ACC-24). A key reads its own state with no permission.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Reader => [Permission::AccessCheckStart],
            self::WhosHereScreen => [Permission::AccessPresenceView],
            self::CheckInTablet => [Permission::EventsCheckInMake],
        };
    }

    /**
     * The types of thing hardware of this type may be located at. Until tools and areas are records,
     * every piece has no location.
     *
     * @return list<HardwareLocationType>
     */
    public function locationTypes(): array
    {
        return match ($this) {
            self::Reader => [HardwareLocationType::Tool, HardwareLocationType::Area],
            self::WhosHereScreen,
            self::CheckInTablet => [HardwareLocationType::Area],
        };
    }

    /**
     * Its pace: how often hardware of this type is expected to call at least, in seconds. A piece not
     * seen for longer than this and ten seconds is offline, and its key reads this as its own.
     */
    public function heartbeatIntervalSeconds(): int
    {
        return match ($this) {
            self::Reader => 30,
            self::WhosHereScreen,
            self::CheckInTablet => 60,
        };
    }

    /**
     * Whether a key of this type is to work only from the building's own network (SEC-60). Every type
     * does: the rule is the type's, and is not made for one type alone.
     */
    public function buildingNetworkOnly(): bool
    {
        return match ($this) {
            self::Reader,
            self::WhosHereScreen,
            self::CheckInTablet => true,
        };
    }

    /**
     * The types of credential a piece of this type reads where it is added with none chosen (ACC-24): a
     * reader starts from the codes a camera reads, and reads cards once an admin says it does. A who's-here
     * screen and a check-in tablet ask no access check, so what they read is used by nothing, a check-in
     * reading a badge and a class pass whatever reads them; every piece reads one type at least, and they
     * start as a reader does.
     *
     * @return list<AccessCredentialType>
     */
    public function startingCredentialTypes(): array
    {
        return match ($this) {
            self::Reader,
            self::WhosHereScreen,
            self::CheckInTablet => AccessCredentialType::codes(),
        };
    }

    /**
     * Whether a piece of this type is pointed at one event, and its key holds its shape only there (HW-11):
     * at that event and the records under it, while the pointing stands and the event's window lasts, and
     * for no other record and no path that names none. A key of any other type holds its shape for every
     * record.
     */
    public function pointsAtAnEvent(): bool
    {
        return match ($this) {
            self::CheckInTablet => true,
            self::Reader,
            self::WhosHereScreen => false,
        };
    }

    /**
     * Whether this type's shape holds the access check, which a demonstration is offered for (R576).
     */
    public function asksTheAccessCheck(): bool
    {
        return in_array(Permission::AccessCheckStart, $this->permissions(), true);
    }
}
