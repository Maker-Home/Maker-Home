<?php

declare(strict_types=1);

namespace Tests\Unit\Permissions;

use App\Contracts\Permissions\InstructedRecord;
use App\Enums\Catalogue\Permission;
use App\Services\Permissions\PermissionFunction;
use App\Support\Api\Caller;
use PHPUnit\Framework\TestCase;

/**
 * The permission function's answer for a list of records an instructor may act on
 * ({@see PermissionFunction::listGranted()}, docs/design.md EVT-11, PRM-15) is for sessions alone: it asks
 * neither a limited holding nor what a record tells of a person, so a record of another type is a fault
 * of the code, refused before anything is read.
 */
final class OfferedForSessionsTest extends TestCase
{
    public function test_a_record_that_is_not_an_event_is_refused_as_a_fault_of_the_code(): void
    {
        $permissions = (new \ReflectionClass(PermissionFunction::class))->newInstanceWithoutConstructor();
        $record = new class implements InstructedRecord
        {
            /**
             * The session it is under.
             */
            #[\Override]
            public function instructedSessionKey(): int
            {
                return 1;
            }
        };

        $this->expectException(\LogicException::class);
        $permissions->listGranted(Caller::nobody(), Permission::EventsAttendanceEdit, [$record]);
    }
}
