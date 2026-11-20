<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Contracts\Memberships\Memberships;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Queues\HeldType;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Services\Badges\BadgeEnrollments;
use App\Support\Memberships\NewMembership;
use Database\Fixtures\MembershipFixture;
use Tests\ApiTestCase;
use Tests\Support\Badges\PhoneKey;

/**
 * An item of the Leaving queue through the API (docs/design.md MEM-19, QUE-2): it is about the person,
 * and counts what they still hold by type; an item of any other queue counts nothing.
 */
final class LeavingQueueItemsTest extends QueuesTestCase
{
    public function test_an_item_of_leaving_counts_what_the_person_still_holds_by_type(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveQueue(QueueKey::Leaving, [$worker['role']], $manager['headers']);
        $this->giveQueue(QueueKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $person = $this->people->person();
        $memberships = $this->app->make(MembershipFixture::class);
        $membership = $this->app->make(Memberships::class)->open(new NewMembership($person, $memberships->plan()));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertInstanceOf(MembershipPeriod::class, $this->app->make(Memberships::class)->recordPeriod($membership, $memberships->day(-60), $memberships->day(-30), MembershipWriter::Payment));
        $enrollments = $this->app->make(BadgeEnrollments::class);
        foreach (['Sample phone', 'Second phone'] as $name) {
            $this->assertInstanceOf(BadgeEnrollment::class, $enrollments->enroll($person, PhoneKey::make()->publicKey(), $name));
        }
        $minor = $this->minorWithoutGuardian();

        $item = $this->itemsOf(QueueKey::Leaving, $worker['headers'])[$person->public_id] ?? null;

        $this->assertNotNull($item, 'The person is an item.');
        $this->assertSame(['type' => 'person', 'id' => $person->public_id], ApiTestCase::withoutTags($item['record']));
        $this->assertSame($person->public_id, $item['person']['id'] ?? null);
        $this->assertSame([['type' => HeldType::Phone->value, 'count' => 2]], ApiTestCase::withoutTags($item['held']));
        $other = $this->itemsOf(QueueKey::GuardianMissing, $worker['headers'])[$minor->public_id] ?? null;
        $this->assertNotNull($other);
        $this->assertArrayHasKey('held', $other);
        $this->assertNull($other['held'], 'An item of another queue counts nothing.');
    }
}
