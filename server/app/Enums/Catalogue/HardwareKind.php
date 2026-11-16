<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

use App\Enums\Hardware\HardwareLocationType;

/**
 * The kinds of hardware (docs/design.md D38, ACC-24, SEC-60): the catalogue `x-catalogues.hardwareKinds`.
 *
 * Hardware is what the organization attaches or places, and each piece is of one kind. A kind is the one
 * place its facts are said: its shape, which is the permissions its key holds and no other; the types of
 * thing it may be located at; its pace, how often it is expected to call at least; and that it works
 * only from the building's own network. An operation never names a kind, so a kind added here is served by every operation as it is.
 */
enum HardwareKind: string
{
    /**
     * A reader at a door or a tool: a person shows it a credential, and it asks the access check whether
     * to let them in or start the tool (ACC-8, ACC-24).
     */
    case Reader = 'reader';

    /**
     * The permissions a key of this kind holds, and the only ones it holds, whoever set it up: its fixed
     * shape (ACC-24). A key reads its own state with no permission.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Reader => [Permission::AccessCheckStart],
        };
    }

    /**
     * The types of thing hardware of this kind may be located at. Until tools and areas are records,
     * every piece has no location.
     *
     * @return list<HardwareLocationType>
     */
    public function locationTypes(): array
    {
        return match ($this) {
            self::Reader => [HardwareLocationType::Tool, HardwareLocationType::Area],
        };
    }

    /**
     * Its pace: how often hardware of this kind is expected to call at least, in seconds. A piece not
     * seen for longer than this and ten seconds is offline, and its key reads this as its own.
     */
    public function expectedEverySeconds(): int
    {
        return match ($this) {
            self::Reader => 30,
        };
    }

    /**
     * Whether a key of this kind is to work only from the building's own network (SEC-60). Every kind
     * does: the rule is the kind's, and is not made for one kind alone.
     */
    public function buildingNetworkOnly(): bool
    {
        return match ($this) {
            self::Reader => true,
        };
    }

    /**
     * Whether this kind's shape holds the access check, which a demonstration is offered for (R576).
     */
    public function asksTheAccessCheck(): bool
    {
        return in_array(Permission::AccessCheckStart, $this->permissions(), true);
    }
}
