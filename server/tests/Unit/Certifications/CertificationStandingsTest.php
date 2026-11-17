<?php

declare(strict_types=1);

namespace Tests\Unit\Certifications;

use App\Enums\Certifications\CertificationState;
use App\Models\Certifications\Certification;
use App\Services\Certifications\CertificationStandings;
use Tests\TestCase;

/**
 * Where a holding of a certification stands, worked out from its last grant's period and the
 * certification's figures (docs/design.md CERT-6, CERT-7, CERT-9, CERT-12, P6), at each boundary day. A
 * period of ten days that opens renewal three days before its end and can be renewed five days after it:
 * current through its seventh day, due for renewal from its eighth through its tenth, expired from its
 * eleventh through its fifteenth, lapsed from its sixteenth. A day before its first is current, as after
 * a renewal made early. One with no validity period is always current, one revoked is revoked whatever its
 * dates, and a change of the validity period counts each period from no earlier than the day it took
 * effect. A renewal's period starts the day after the old one ends, early or late; a grant after a lapse,
 * or to nobody, starts that day. Every day is built from today.
 */
final class CertificationStandingsTest extends TestCase
{
    private CertificationStandings $standings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->standings = new CertificationStandings;
    }

    public function test_each_state_holds_from_its_first_day_to_its_last(): void
    {
        $certification = $this->certification(10, 3, 5);
        $expected = [
            -1 => CertificationState::Current,
            0 => CertificationState::Current,
            6 => CertificationState::Current,
            7 => CertificationState::DueForRenewal,
            9 => CertificationState::DueForRenewal,
            10 => CertificationState::Expired,
            14 => CertificationState::Expired,
            15 => CertificationState::Lapsed,
            400 => CertificationState::Lapsed,
        ];

        foreach ($expected as $offset => $state) {
            $this->assertSame($state, $this->standings->standing($certification, $this->day(0), false, $this->day($offset))->state, "Day {$offset} of the period.");
        }
        $standing = $this->standings->standing($certification, $this->day(0), false, $this->day(0));
        $this->assertSame([$this->day(0), $this->day(9), $this->day(7), $this->day(14)], [$standing->validFrom, $standing->validUntil, $standing->renewableFrom, $standing->renewableUntil]);
    }

    public function test_a_revoked_holding_is_revoked_on_every_day_and_keeps_its_dates(): void
    {
        $certification = $this->certification(10, 3, 5);

        foreach ([0, 8, 12, 30] as $offset) {
            $this->assertSame(CertificationState::Revoked, $this->standings->standing($certification, $this->day(0), true, $this->day($offset))->state);
        }
        $this->assertSame($this->day(9), $this->standings->standing($certification, $this->day(0), true, $this->day(0))->validUntil);
    }

    public function test_one_with_no_validity_period_is_always_current_and_has_no_end(): void
    {
        $standing = $this->standings->standing($this->certification(null, 3, 5), $this->day(0), false, $this->day(36500));

        $this->assertSame([CertificationState::Current, $this->day(0), null, null, null], [$standing->state, $standing->validFrom, $standing->validUntil, $standing->renewableFrom, $standing->renewableUntil]);
    }

    public function test_no_window_before_the_end_leaves_it_current_to_its_last_day_and_none_after_lapses_it_the_next(): void
    {
        $certification = $this->certification(10, 0, 0);

        $this->assertSame(CertificationState::Current, $this->standings->standing($certification, $this->day(0), false, $this->day(9))->state);
        $this->assertSame(CertificationState::Lapsed, $this->standings->standing($certification, $this->day(0), false, $this->day(10))->state);
    }

    public function test_a_window_longer_than_the_period_opens_renewal_on_its_first_day(): void
    {
        $standing = $this->standings->standing($this->certification(10, 30, 5), $this->day(0), false, $this->day(0));

        $this->assertSame([CertificationState::DueForRenewal, $this->day(0)], [$standing->state, $standing->renewableFrom]);
    }

    public function test_a_change_of_the_validity_period_counts_a_period_from_the_day_it_took_effect(): void
    {
        $certification = $this->certification(10, 3, 5, appliesFrom: $this->day(20));

        $before = $this->standings->standing($certification, $this->day(0), false, $this->day(25));
        $after = $this->standings->standing($certification, $this->day(30), false, $this->day(30));

        $this->assertSame([CertificationState::Current, $this->day(20), $this->day(29)], [$before->state, $before->validFrom, $before->validUntil]);
        $this->assertSame([$this->day(30), $this->day(39)], [$after->validFrom, $after->validUntil], 'A period that starts after the change counts from its own start.');
    }

    public function test_a_renewal_starts_the_day_after_the_old_period_ends_early_or_late_and_a_lapse_starts_afresh(): void
    {
        $certification = $this->certification(10, 3, 5);
        $on = fn (int $offset): string => $this->standings->renewalStartsOn($this->standings->standing($certification, $this->day(0), false, $this->day($offset)), $this->day($offset));

        $this->assertSame($this->day(10), $on(8), 'Early, it starts after the old end, so nothing is lost.');
        $this->assertSame($this->day(10), $on(12), 'Late, it still starts after the old end.');
        $this->assertSame($this->day(20), $on(20), 'After a lapse it starts that day.');
        $this->assertSame($this->day(3), $on(3), 'A holding still current gives no renewal, and a grant starts that day.');
        $this->assertSame($this->day(5), $this->standings->renewalStartsOn($this->standings->standing($this->certification(null, 3, 5), $this->day(0), false, $this->day(5)), $this->day(5)));
    }

    public function test_only_current_and_due_for_renewal_count(): void
    {
        $this->assertSame(
            [CertificationState::Current, CertificationState::DueForRenewal],
            array_values(array_filter(CertificationState::cases(), static fn (CertificationState $state): bool => $state->counts())),
        );
    }

    /**
     * A certification of the figures given, as an admin would define it, not saved.
     *
     * @param  ?int  $validityDays  Its validity period; null for none.
     * @param  int  $opens  The days before the end that renewal opens.
     * @param  int  $after  The days after the end it can be renewed.
     * @param  ?string  $appliesFrom  The day a change of its validity period took effect; null for none.
     */
    private function certification(?int $validityDays, int $opens, int $after, ?string $appliesFrom = null): Certification
    {
        return new Certification([
            'name' => 'Sample certification',
            'description' => '',
            'validity_days' => $validityDays,
            'validity_applies_from' => $appliesFrom,
            'renewal_opens_days' => $opens,
            'renewable_days_after_expiry' => $after,
            'renews_by_refresher_course' => false,
            'renews_by_course' => false,
            'renews_by_grant' => true,
            'granted_by_hand' => true,
        ]);
    }

    /**
     * A day some days from today, `Y-m-d`.
     *
     * @param  int  $offset  How many days on; negative for before.
     */
    private function day(int $offset): string
    {
        return now()->utc()->startOfDay()->addDays($offset)->format('Y-m-d');
    }
}
