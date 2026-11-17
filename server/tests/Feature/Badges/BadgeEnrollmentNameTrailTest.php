<?php

declare(strict_types=1);

namespace Tests\Feature\Badges;

use App\Models\Badges\BadgeEnrollment;
use App\Services\Badges\BadgeEnrollments;
use Tests\Support\Audit\PersonFieldTrail;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\TableText;

/**
 * What a phone enrolled for a badge is listed by is a sensitive field of its owner (docs/design.md AUD-7,
 * AUD-9, R159, ACC-5): its value is kept apart from the entry and removed with the record's kept-apart
 * values. Its answer gives it with no visibility class, so the trail shows it to nobody.
 */
final class BadgeEnrollmentNameTrailTest extends BadgesTestCase
{
    use PersonFieldTrail;

    public function test_a_phones_name_is_kept_apart_shown_to_nobody_and_removable(): void
    {
        $person = $this->callers->signedIn($this->states->inGoodStanding())['person'];
        $name = 'Work phone '.bin2hex(random_bytes(6));

        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($person, PhoneKey::make()->publicKey(), $name);

        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);
        $this->assertFalse(TableText::anyHolds(['audit_entries'], $name));
        $this->assertPersonFieldsKeptApart('badgeEnrollment', $enrollment->public_id, $person->public_id, ['name' => [$name, null]]);
    }
}
