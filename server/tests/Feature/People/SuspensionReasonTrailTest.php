<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Suspension;
use App\Support\ActedBy;
use Tests\Support\Audit\PersonFieldTrail;
use Tests\Support\TableText;

/**
 * Why a person was suspended is a sensitive field of theirs (docs/design.md AUD-7, AUD-9, MEM-10): its
 * value is kept apart from the entry, read in the trail by whoever may see the person's suspension, the
 * admin class, and removed with the record's kept-apart values.
 */
final class SuspensionReasonTrailTest extends PeopleTestCase
{
    use PersonFieldTrail;

    public function test_the_reason_is_kept_apart_read_by_the_admin_class_and_removable(): void
    {
        $person = $this->fixture->person();
        $admin = $this->fixture->person();
        $reason = 'Left the laser cutter running '.bin2hex(random_bytes(6));

        $suspension = $this->app->make(SuspensionRepository::class)->suspend($person, $reason, ActedBy::person($admin));

        $this->assertInstanceOf(Suspension::class, $suspension);
        $this->assertFalse(TableText::anyHolds(['audit_entries'], $reason));
        $this->assertPersonFieldsKeptApart('suspension', $suspension->public_id, $person->public_id, ['reason' => [$reason, VisibilityClass::Admin]]);
    }
}
