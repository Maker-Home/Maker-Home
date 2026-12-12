<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Support\Api\RequestMemo;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\PersonStatus;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * Where a person stands is answered the same with the request's memo on as with it off (P6): what the memo keeps of
 * a person on a day is kept by both, so a second person, or a second day of the same person, is never answered
 * what the first was. The real service is asked, as a read of the API asks it.
 */
final class StandingMemoTest extends MembershipsTestCase
{
    public function test_a_person_on_two_days_and_two_people_on_one_day_stand_as_they_do_with_the_memo_off(): void
    {
        $member = $this->people->person();
        $this->paid($member, -10, 5);
        $other = $this->people->person();
        $this->paid($other, 20, 40);
        $asked = [[$member, 0], [$member, 60], [$other, 0], [$other, 30]];
        $standings = $this->app->make(MembershipStatuses::class);
        $off = array_map(fn (array $each): array => self::shown($standings->getStatusOnDate($each[0], $this->fixture->day($each[1]))), $asked);
        $this->assertNotSame($off[0], $off[1], 'The two days of the member stand apart.');
        $this->assertNotSame($off[0], $off[2], 'The two people stand apart on the same day.');

        $memo = $this->app->make(RequestMemo::class);
        $memo->begin();
        try {
            $on = array_map(fn (array $each): array => self::shown($standings->getStatusOnDate($each[0], $this->fixture->day($each[1]))), $asked);
            $statements = 0;
            DB::listen(static function () use (&$statements): void {
                $statements++;
            });
            $again = self::shown($standings->getStatusOnDate($member, $this->fixture->day(0)));
            $kept = $statements;
        } finally {
            $memo->end();
        }

        $this->assertSame($off, $on);
        $this->assertSame($off[0], $again);
        $statements = 0;
        $standings->getStatusOnDate($member, $this->fixture->day(0));
        $this->assertLessThan($statements, $kept, 'The memo kept what the first ask read.');
    }

    /**
     * What a standing shows: the standing, the membership it comes from and the day it is paid through.
     *
     * @param  PersonStatus  $standing  The standing.
     * @return array{0: ?string, 1: ?int, 2: ?string}
     */
    private static function shown(PersonStatus $standing): array
    {
        return [$standing->standing?->value, $standing->membership?->id, $standing->paidThrough];
    }

    /**
     * A membership of the person's, paid for some days.
     *
     * @param  Person  $holder  Who holds it.
     * @param  int  $from  The first day, from today.
     * @param  int  $through  The last paid day, from today.
     */
    private function paid(Person $holder, int $from, int $through): void
    {
        $memberships = $this->app->make(MembershipRepository::class);
        $membership = $memberships->create(new NewMembership($holder, $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($membership, $this->fixture->day($from), $this->fixture->day($through), MembershipWriter::Payment));
    }
}
