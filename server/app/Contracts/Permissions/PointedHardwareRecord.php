<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

/**
 * A record that the key of hardware pointed at an event reaches (docs/design.md HW-11): the event, its
 * registrations and their check-ins, and no other record of the event. Such a key reaches an event's
 * record only where the record is one of these and of that event; what else an instructor of the class
 * reaches ({@see InstructedRecord}), the hardware pointed at the class above all, it never reaches.
 */
interface PointedHardwareRecord extends InstructedRecord {}
