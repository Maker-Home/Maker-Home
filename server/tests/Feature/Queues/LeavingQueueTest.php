<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Queues\HeldType;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Items\UnitRelease;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Items\RecurringItems;
use App\Services\Memberships\MembershipDays;
use App\Services\PrintedCodes\PrintedCodes;
use App\Support\ActedBy;
use App\Support\Queues\HeldCount;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use Carbon\CarbonImmutable;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PrintedCodeFixture;
use Database\Fixtures\RecurringItemFixture;
use Tests\Feature\Registrations\RegistrationsTestCase;
use Tests\Support\Badges\PhoneKey;

/**
 * The Leaving queue (docs/design.md MEM-19, QUE-2, QUE-3): a person whose membership lapsed or ended,
 * whom none covers now, is an item while they still hold something any part reports (a unit of a
 * service, a coming registration, a printed code, a phone with their badge), counted by type. Each thing
 * given up leaves the count, and the item goes when nothing is held, or when they join again.
 */
final class LeavingQueueTest extends RegistrationsTestCase
{
    public function test_a_lapsed_member_is_an_item_for_each_thing_held_until_each_is_given_up(): void
    {
        $admin = $this->people->person();
        $person = $this->holderOf($this->fixture->lapsed());
        $item = $this->app->make(ItemFixture::class);
        $kept = $item->item();
        $unit = $item->unit($kept);
        $this->app->make(RecurringItemFixture::class)->brought($person, $item->term($kept, PlanTerm::Yearly), $unit, -25);
        $registration = $this->registrations->byAdmin($this->twoPriceClass(), $person, $admin);
        $code = $this->app->make(PrintedCodeFixture::class)->code($person)->code;
        $phone = $this->app->make(BadgeEnrollments::class)->enroll($person, PhoneKey::make()->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $phone);

        $this->assertSame([HeldType::Unit->value => 1, HeldType::Registration->value => 1, HeldType::PrintedCode->value => 1, HeldType::Phone->value => 1], $this->heldOf($person));

        $this->assertInstanceOf(UnitRelease::class, $this->app->make(RecurringItems::class)->confirmEmpty($unit, ActedBy::person($admin)));
        $this->assertSame([HeldType::Registration->value => 1, HeldType::PrintedCode->value => 1, HeldType::Phone->value => 1], $this->heldOf($person), 'A unit found empty is held no more.');
        $this->registrations->canceled($registration, $admin);
        $this->assertSame([HeldType::PrintedCode->value => 1, HeldType::Phone->value => 1], $this->heldOf($person), 'A canceled registration is held no more.');
        $this->app->make(PrintedCodes::class)->revoke($code);
        $this->assertSame([HeldType::Phone->value => 1], $this->heldOf($person), 'A revoked code is held no more.');
        $this->app->make(BadgeEnrollments::class)->revoke($phone);

        $this->assertNull($this->reader()->find($person->publicId()), 'Nothing is held, so the item has gone.');
        $this->assertNotContains($person->public_id, $this->listed());
    }

    public function test_a_member_in_good_standing_or_in_grace_who_holds_something_is_no_item(): void
    {
        $good = $this->holderOf($this->fixture->inGoodStanding());
        $grace = $this->holderOf($this->fixture->inGrace());
        $nonmember = $this->people->person();
        foreach ([$good, $grace, $nonmember] as $person) {
            $this->app->make(PrintedCodeFixture::class)->code($person);
        }

        $listed = $this->listed();

        foreach ([$good, $grace, $nonmember] as $person) {
            $this->assertNull($this->reader()->find($person->publicId()));
            $this->assertNotContains($person->public_id, $listed);
        }
    }

    public function test_a_past_event_and_a_revoked_code_are_not_held(): void
    {
        $person = $this->holderOf($this->fixture->lapsed());
        $this->app->make(PrintedCodeFixture::class)->revoked($person);
        $this->registrations->byAdmin($this->twoPriceClass(), $person, $this->people->person());
        $this->assertSame([HeldType::Registration->value => 1], $this->heldOf($person));

        $this->travel(11)->days();

        $this->assertNull($this->reader()->find($person->publicId()), 'The event has ended, so its registration is held no more.');
    }

    public function test_a_person_who_joins_again_leaves_the_queue(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $person = $this->holderOf($membership);
        $this->app->make(PrintedCodeFixture::class)->code($person);
        $lapsedOn = $this->fixture->day(20 + MembershipFixture::GRACE_DAYS + 1);
        $before = $this->reader()->find($person->publicId());
        $this->assertNull($before, 'In good standing, they are no item.');

        $this->travel(40)->days();

        $fact = $this->reader()->find($person->publicId());
        $this->assertNotNull($fact);
        $this->assertSame($lapsedOn, $this->app->make(MembershipDays::class)->dayOf($fact->since), 'The fact holds from the day its grace ran out, the code being older.');

        $this->assertInstanceOf(MembershipPeriod::class, $this->app->make(Memberships::class)->recordPeriod($membership, $this->fixture->day(-1), $this->fixture->day(29), MembershipWriter::Payment));

        $this->assertNull($this->reader()->find($person->publicId()), 'A membership covers them again.');
        $this->assertNotContains($person->public_id, $this->listed());
    }

    public function test_an_item_returned_after_everything_was_given_back_holds_since_it_returned(): void
    {
        $person = $this->holderOf($this->fixture->lapsed());
        $code = $this->app->make(PrintedCodeFixture::class)->code($person)->code;
        $this->app->make(PrintedCodes::class)->revoke($code);
        $this->travel(2)->days();
        $made = CarbonImmutable::now();

        $this->app->make(PrintedCodeFixture::class)->code($person);

        $fact = $this->reader()->find($person->publicId());
        $this->assertNotNull($fact);
        $this->assertGreaterThanOrEqual($made->getTimestamp(), $fact->since->getTimestamp(), 'A take made before it left is not carried over.');
    }

    /**
     * The person a membership of one person is held by.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holderOf(Membership $membership): Person
    {
        return $this->stored(Person::class)->whereKey($membership->person_id)->firstOrFail();
    }

    /**
     * The Leaving queue's reader.
     */
    private function reader(): QueueReader
    {
        $reader = $this->app->make(QueueDeclarations::class)->find(QueueKey::Leaving)?->reader();
        $this->assertNotNull($reader, 'The queue is declared.');

        return $reader;
    }

    /**
     * What the item about a person counts, by type; asserts it is listed and found alike.
     *
     * @param  Person  $person  The person.
     * @return array<string, int>
     */
    private function heldOf(Person $person): array
    {
        $fact = $this->reader()->find($person->publicId());
        $this->assertNotNull($fact, 'The person is an item.');
        $this->assertContains($person->public_id, $this->listed());
        $held = [];
        foreach ($fact->held as $count) {
            $this->assertInstanceOf(HeldCount::class, $count);
            $held[$count->type->value] = $count->count;
        }

        return $held;
    }

    /**
     * The ids of the people listed in the queue now.
     *
     * @return list<string>
     */
    private function listed(): array
    {
        return array_map(static fn (QueueFact $fact): string => $fact->recordId->value, $this->reader()->items());
    }
}
