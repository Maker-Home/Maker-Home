<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Queues\LeavingSource;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Queues\HeldType;
use App\Models\AccessCards\AccessCard;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCards;
use App\Services\AccessCards\LeavingAccessCards;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
use App\Services\Events\LeavingInstructorDuties;
use App\Support\EventGround\EventCategoryFacts;
use App\Support\Events\EventPlaceInput;
use App\Support\Memberships\NewMembership;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessCardFixture;
use Database\Fixtures\EventCategoryFixture;
use Database\Fixtures\EventFixture;
use Database\Fixtures\MembershipFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\Badges\PhoneKey;

/**
 * An item of the Leaving queue through the API (docs/design.md MEM-19, QUE-2): it is about the person,
 * and counts what they still hold by type, the coming events they teach and the access cards assigned to
 * them among it; an item of any other queue counts nothing. Each source reads in one statement however
 * many people it is asked about.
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

    public function test_a_leaver_who_only_teaches_coming_events_is_an_item_counting_them_since_the_oldest_duty(): void
    {
        $person = $this->leaver();
        $category = $this->app->make(EventCategoryFixture::class)->category('Leaving duty category');
        $soon = CarbonImmutable::now()->addHour()->toDateTimeImmutable();
        $later = CarbonImmutable::now()->addDays(10)->toDateTimeImmutable();
        $this->taught('Leaving duty soon over', $category, $soon, minutes: 30, instructors: [$person]);
        $canceled = $this->taught('Leaving duty called off', $category, $later, instructors: [$person]);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($canceled, 'Called off for the test.'));
        $other = $this->people->person();
        $this->assertTrue($this->app->make(EventInstructors::class)->set($this->taught('Leaving duty handed on', $category, $later, instructors: [$person, $other]), [$other]));
        $this->travel(1)->days();
        $first = $this->taught('Leaving duty first', $category, $later, instructors: [$person]);
        $this->travel(1)->hours();
        $this->taught('Leaving duty second', $category, $later, meetings: 2, instructors: [$person]);
        $worker = $this->leavingWorker();

        $item = $this->itemsOf(QueueKey::Leaving, $worker)[$person->public_id] ?? null;

        $this->assertNotNull($item, 'Teaching a coming event alone puts them on the queue.');
        $this->assertSame([['type' => HeldType::InstructorDuty->value, 'count' => 2]], ApiTestCase::withoutTags($item['held']), 'A past, a canceled and a handed-on event are not counted.');
        $since = $this->app->make(LeavingInstructorDuties::class)->heldBy([$person->id])[$person->id]->since ?? null;
        $row = (new EventInstructor)->newQuery()->where('event_id', $first->id)->where('person_id', $person->id)->firstOrFail();
        $this->assertNotNull($since);
        $this->assertSame($row->created_at->getTimestamp(), $since->getTimestamp(), 'Held since the oldest duty counted was given.');
    }

    public function test_a_leaver_who_only_holds_access_cards_is_an_item_counting_those_still_assigned(): void
    {
        $worker = $this->leavingWorker();
        $person = $this->leaver();
        $cards = $this->app->make(AccessCardFixture::class);
        $kept = $cards->newNumber();
        $returned = $cards->newNumber();
        $cards->assign($person, $kept);
        $this->assertInstanceOf(AccessCard::class, $this->app->make(AccessCards::class)->unassign($cards->assign($person, $returned)));

        $response = $this->callOperation('GET', '/api/v1/queues/leaving/items?limit=200', headers: $worker);
        $item = $this->itemsOf(QueueKey::Leaving, $worker)[$person->public_id] ?? null;

        $response->assertStatus(200);
        $this->assertNotNull($item, 'An assigned card alone puts them on the queue.');
        $this->assertSame([['type' => HeldType::AccessCard->value, 'count' => 1]], ApiTestCase::withoutTags($item['held']), 'A card unassigned is not counted.');
        foreach ([$kept, $returned] as $number) {
            $this->assertFalse(str_contains((string) $response->getContent(), $number), 'No card number is in the answer.');
        }
    }

    public function test_each_new_source_reads_in_one_statement_however_many_people_it_is_asked_about(): void
    {
        $category = $this->app->make(EventCategoryFixture::class)->category('Leaving cost category');
        $cards = $this->app->make(AccessCardFixture::class);
        $people = [];
        for ($made = 0; $made < 3; $made++) {
            $person = $this->people->person();
            $this->taught('Leaving cost event', $category, CarbonImmutable::now()->addDays(5)->toDateTimeImmutable(), instructors: [$person]);
            $cards->assign($person);
            $people[] = $person->id;
        }

        foreach ([LeavingInstructorDuties::class, LeavingAccessCards::class] as $class) {
            $source = $this->app->make($class);
            $this->assertInstanceOf(LeavingSource::class, $source);
            $one = $this->statementsOf(static fn (): array => $source->heldBy([$people[0]]));
            $many = $this->statementsOf(static fn (): array => $source->heldBy($people));
            $everyone = $this->statementsOf(static fn (): array => $source->heldBy(null));

            $this->assertSame([1, 1, 1], [$one, $many, $everyone], "{$class} reads in one statement.");
            $this->assertCount(3, array_intersect_key($source->heldBy($people), array_flip($people)));
        }
    }

    /**
     * A general event nobody registers for, made through the part and published, taught by the people given.
     *
     * @param  string  $title  What it is called.
     * @param  EventCategoryFacts  $category  Its category.
     * @param  \DateTimeImmutable  $start  Its first meeting's start.
     * @param  list<Person>  $instructors  Who teaches it.
     * @param  int  $minutes  How long each meeting lasts.
     * @param  int  $meetings  How many meetings, a week apart.
     */
    private function taught(string $title, EventCategoryFacts $category, \DateTimeImmutable $start, array $instructors, int $minutes = 120, int $meetings = 1): Event
    {
        $place = new EventPlaceInput(EventPlaceType::Elsewhere, words: 'A bench the leaving test gives');

        return $this->app->make(EventFixture::class)->event($title, [$category], $place, $start, ['registration' => EventRegistration::None], $minutes, $meetings, instructors: $instructors);
    }

    /**
     * The headers of a worker given the Leaving queue.
     *
     * @return array<string, string>
     */
    private function leavingWorker(): array
    {
        $worker = $this->worker();
        $this->giveQueue(QueueKey::Leaving, [$worker['role']], $this->manager()['headers']);

        return $worker['headers'];
    }

    /**
     * A person whose only membership lapsed a month ago.
     */
    private function leaver(): Person
    {
        $person = $this->people->person();
        $memberships = $this->app->make(MembershipFixture::class);
        $membership = $this->app->make(Memberships::class)->open(new NewMembership($person, $memberships->plan()));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertInstanceOf(MembershipPeriod::class, $this->app->make(Memberships::class)->recordPeriod($membership, $memberships->day(-60), $memberships->day(-30), MembershipWriter::Payment));

        return $person;
    }

    /**
     * How many statements a piece of work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $seen = new \ArrayObject;
        DB::listen(static function (QueryExecuted $query) use ($seen): void {
            $seen->append($query->sql);
        });
        $before = $seen->count();
        $work();
        $made = $seen->count() - $before;
        $seen->exchangeArray([]);

        return $made;
    }
}
