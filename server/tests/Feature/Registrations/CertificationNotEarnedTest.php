<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Events\EventPlaceType;
use App\Models\Certifications\Certification;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Events\EventBook;
use App\Services\Memberships\MembershipDays;
use App\Services\Registrations\CertificationNotEarnedTaskList;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Registrations\Registrations;
use App\Support\ActedBy;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use App\Support\Events\MeetingAreaInput;
use App\Support\Events\MeetingInput;
use App\Support\Refusal;
use App\Support\Tasks\TaskFact;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Purchases\ShownPurchaseTotal;

/**
 * A certification on its way that was not earned in time (docs/design.md CERT-5, QUE-2, QUE-3): when the
 * earlier class's attendance is submitted without the person's completion they are told, and the later
 * registration is a task of the list of certifications not earned from that moment; so is one whose
 * class's first meeting starts with the certification not held. It leaves when the certification is
 * granted or the registration is canceled. A registration confirmed after its earlier seat went is an item
 * at once, as is one whose earlier class is canceled or moved past it, and each stands. A class that has
 * started is judged by the certification as it stood then. The task list reads in a fixed number of
 * statements. The notice about a child goes to the child and their guardians. An admin's registration
 * past the requirement is never an item. The read of a registration says what it rests on and what is
 * linked to it.
 */
final class CertificationNotEarnedTest extends OnItsWayTestCase
{
    public function test_attendance_submitted_without_the_persons_completion_tells_them_and_makes_an_item_until_the_certification_is_granted(): void
    {
        [$safety, $earlier, $later, $member, $resting] = $this->resting();
        $completer = $this->member();
        $done = $this->registrations->registered($earlier, $completer)->registrations[0];
        $this->registrations->registered($later, $completer);
        $this->assertNull($this->item($resting), 'No item while the certification is on its way.');

        $this->submit($earlier, [$done]);

        $item = $this->item($resting);
        $this->assertNotNull($item);
        $this->assertSame($member->id, $item->person?->id);
        $this->assertEquals(CarbonImmutable::now()->toDateTimeImmutable(), $item->since);
        $this->assertSame([RegistrationNotices::NOT_EARNED], array_values(array_filter($this->noticesFor($resting->public_id), static fn (string $key): bool => $key === RegistrationNotices::NOT_EARNED)));
        $this->assertSame([], array_values(array_filter($this->noticesFor($this->registrationOf($later, $completer)->public_id), static fn (string $key): bool => $key === RegistrationNotices::NOT_EARNED)), 'Who completed is not told.');
        $this->assertNull($this->item($this->registrationOf($later, $completer)));

        $this->hold($member, $safety);
        $this->assertNull($this->item($resting), 'Granting the certification takes it out.');
    }

    public function test_the_notice_says_which_class_was_not_completed_and_what_the_later_one_needs(): void
    {
        [$safety, $earlier, $later, $member, $resting] = $this->resting();
        $this->submit($earlier);

        $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::NOT_EARNED, $resting->public_id, $this->registrationOf($earlier, $member)->public_id));

        $sent = end($this->notifier->sent);
        $this->assertIsArray($sent);
        $book = $this->app->make(EventBook::class);
        $this->assertSame($book->rulesOf($earlier)->title, $sent['target']->parameters['earlier']);
        $this->assertSame($book->rulesOf($later)->title, $sent['target']->parameters['event']);
        $this->assertSame($safety->name, $sent['target']->parameters['certification']);
        $this->assertSame('you', $sent['target']->parameters['person']);
    }

    public function test_a_later_class_that_starts_without_the_certification_held_is_an_item_until_its_registration_is_canceled(): void
    {
        [, , $later, $member, $resting] = $this->resting();
        $first = $this->app->make(EventBook::class)->meetingsOf([$later])[$later->id][0];

        $this->travelTo(CarbonImmutable::instance($first->starts_at)->addMinutes(5));

        $item = $this->item($resting);
        $this->assertNotNull($item, 'The earlier class ended with its attendance not submitted, and the later one has started.');
        $this->assertEquals($first->starts_at->toDateTimeImmutable(), $item->since);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Registrations::class)->cancel($resting, ActedBy::person($member), true, 'Not certified in time.'));
        $this->assertNull($this->item($resting), 'Canceling it takes it out.');
    }

    public function test_an_admins_registration_past_the_requirement_is_no_item(): void
    {
        $earlierCourse = $this->course();
        $safety = $this->grants($earlierCourse);
        $later = $this->classOf($this->course(requires: $safety), 10);
        $member = $this->member();
        $registration = $this->registrations->byAdmin($later, $member, $this->people->withSignIn());
        $first = $this->app->make(EventBook::class)->meetingsOf([$later])[$later->id][0];

        $this->travelTo(CarbonImmutable::instance($first->starts_at)->addMinutes(5));

        $this->assertFalse($this->stored(Registration::class)->whereKey($registration->id)->sole()->certification_on_its_way);
        $this->assertNull($this->item($registration));
    }

    public function test_the_read_of_a_registration_says_what_it_rests_on_and_what_is_linked_to_it(): void
    {
        [$safety, $earlier, $later, $member, $resting] = $this->resting();
        [, $as] = $this->signedIn(person: $member);
        $seat = $this->registrationOf($earlier, $member);
        $book = $this->app->make(EventBook::class);
        $days = $this->app->make(MembershipDays::class);
        $ends = $book->meetingsOf([$earlier])[$earlier->id][0]->ends_at;

        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$resting->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('restsOn', [['certification' => ['id' => $safety->public_id, 'name' => $safety->name], 'registration' => ['id' => $seat->public_id, 'event' => ['id' => $earlier->public_id, 'name' => $book->rulesOf($earlier)->title], 'endsOn' => $days->dayOf($ends)]]])
            ->assertJsonPath('linked.0.id', $seat->public_id)->assertJsonPath('linked.0.link', 'thisRestsOn');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$seat->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('restsOn', [])
            ->assertJsonPath('linked.0.id', $resting->public_id)->assertJsonPath('linked.0.event.id', $later->public_id)->assertJsonPath('linked.0.link', 'restsOnThis');
    }

    public function test_a_registration_confirmed_after_its_earlier_seat_went_is_an_item_at_once_and_stands(): void
    {
        foreach (['person', 'admin'] as $who) {
            $earlierCourse = $this->course();
            $safety = $this->grants($earlierCourse);
            $earlier = $this->classOf($earlierCourse, 3);
            $later = $this->classOf($this->course(3000, $safety), 10);
            $member = $this->member();
            [, $as] = $this->signedIn(person: $member);
            $seat = $this->registrations->registered($earlier, $member)->registrations[0];
            $bought = $this->buy($later, [], $as)->assertStatus(201);
            $begun = $this->callOperationFromRead('POST', '/api/v1/purchases/'.$bought->json('purchase.id').'/checkouts', ['secret' => (string) $bought->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $bought->json('purchase.id'))], [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(201);

            $this->completeCheckout((string) $begun->json('checkout.id'), (string) $begun->json('secret'))->assertStatus(202);

            // While the card payment goes through, the earlier seat goes.
            if ($who === 'person') {
                $this->cancel($seat, $as)->assertStatus(200)->assertJsonPath('registration.state', 'canceled');
            } else {
                $this->assertNotInstanceOf(Refusal::class, $this->app->make(Registrations::class)->cancel($seat, ActedBy::person($this->people->withSignIn()), true, 'An admin let it go.'));
            }
            $this->work();

            $resting = $this->registrationOf($later, $member);
            $this->assertNotNull($resting->confirmed_at, $who);
            $this->assertNull($resting->canceled_at, $who.': a payment that has succeeded is not undone.');
            $this->assertTrue($resting->certification_on_its_way, $who);
            $this->assertNotNull($this->item($resting), $who.': it is an item at once.');
        }
    }

    public function test_an_item_is_made_at_once_when_the_earlier_class_is_canceled_or_moved_past_the_later_one_and_the_later_registration_stands(): void
    {
        $book = $this->app->make(EventBook::class);
        foreach (['canceled', 'moved'] as $what) {
            [, $earlier, $later, , $resting] = $this->resting();
            if ($what === 'canceled') {
                $this->assertInstanceOf(Event::class, $book->cancel($earlier, 'The instructor is away.'));
            } else {
                $meeting = $book->meetingsOf([$earlier])[$earlier->id][0];
                $start = $this->at(12);
                $this->assertInstanceOf(Event::class, $book->schedule($earlier, new EventSchedule([new MeetingInput($meeting->public_id, $start, $start->modify('+2 hours'), [new MeetingAreaInput($this->ground->area()->id)])], new EventPlaceInput(EventPlaceType::Area), 'The room is being painted.'), true));
            }

            $this->assertNotNull($this->item($resting), $what);
            $this->assertNull($this->registrationOf($later, $this->stored(Person::class)->whereKey($resting->person_id)->sole())->canceled_at, $what);
        }
    }

    public function test_a_certification_held_when_the_later_class_started_makes_no_item_when_it_expires_or_is_revoked_afterwards(): void
    {
        $earlierCourse = $this->course();
        $safety = $this->grants($earlierCourse, 30);
        $earlier = $this->classOf($earlierCourse, 3);
        $later = $this->classOf($this->course(requires: $safety), 10);
        $member = $this->member();
        $seat = $this->registrations->registered($earlier, $member)->registrations[0];
        $this->register($member, $later, $this->signedIn(person: $member)[1])->assertStatus(201);
        $resting = $this->registrationOf($later, $member);
        $this->submit($earlier, [$seat]);
        $first = $this->app->make(EventBook::class)->meetingsOf([$later])[$later->id][0];

        $this->travelTo(CarbonImmutable::instance($first->starts_at)->addMinutes(5));
        $this->assertNull($this->item($resting), 'It was held when the class started.');

        $this->travelTo(CarbonImmutable::instance($first->starts_at)->addDays(60));
        $this->assertNull($this->item($resting), 'It expired long after the class began.');

        $this->revoke($member, $safety);
        $this->assertNull($this->item($resting), 'It was revoked after the class began.');
    }

    public function test_the_task_list_costs_the_same_statements_however_many_registered_on_their_way(): void
    {
        $this->resting();
        $first = $this->statementsOfTheTaskList();
        foreach (range(1, 5) as $ignored) {
            $this->resting();
        }

        $this->assertSame($first, $this->statementsOfTheTaskList());
    }

    public function test_the_notice_about_a_child_goes_to_the_child_and_their_guardians_and_none_goes_where_another_seat_still_gives_it(): void
    {
        $earlierCourse = $this->course();
        $safety = $this->grants($earlierCourse);
        $earlier = $this->classOf($earlierCourse, 3);
        $later = $this->classOf($this->course(requires: $safety), 10);
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        [, $as] = $this->signedIn(person: $guardian);
        $this->registrations->registered($earlier, $guardian);
        $this->registrations->registered($earlier, $child, [], $guardian);
        $this->register($guardian, $later, $as, ['attendeeIds' => [$child->public_id]])->assertStatus(201);
        $other = $this->member();
        $this->registrations->registered($earlier, $other);
        $this->registrations->registered($this->classOf($earlierCourse, 4), $other);
        $this->register($other, $later, $this->signedIn(person: $other)[1])->assertStatus(201);
        $this->submit($earlier);

        $this->assertSame([], array_values(array_filter($this->noticesFor($this->registrationOf($later, $other)->public_id), static fn (string $key): bool => $key === RegistrationNotices::NOT_EARNED)), 'Another seat still gives it.');
        $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::NOT_EARNED, $this->registrationOf($later, $child)->public_id, $this->registrationOf($earlier, $child)->public_id));
        $told = [];
        foreach ($this->notifier->sent as $sent) {
            if ($sent['key'] === RegistrationNotices::NOT_EARNED) {
                $told[(int) $sent['target']->recipient->person?->id] = $sent['target']->parameters['person'];
            }
        }
        ksort($told);
        $expected = [$child->id => 'you', $guardian->id => $child->display_name];
        ksort($expected);
        $this->assertSame($expected, $told);
    }

    /**
     * How many statements the task list's tasks and count take.
     */
    private function statementsOfTheTaskList(): int
    {
        $taskList = $this->app->make(CertificationNotEarnedTaskList::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $taskList->items();
        $taskList->count();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * A member with a seat in an earlier class and a registration in a later one that rests on it.
     *
     * @return array{0: Certification, 1: Event, 2: Event, 3: Person, 4: Registration}
     */
    private function resting(): array
    {
        $earlierCourse = $this->course();
        $safety = $this->grants($earlierCourse);
        $earlier = $this->classOf($earlierCourse, 3);
        $later = $this->classOf($this->course(requires: $safety), 10);
        $member = $this->member();
        $this->registrations->registered($earlier, $member);
        $this->register($member, $later, $this->signedIn(person: $member)[1])->assertStatus(201);

        return [$safety, $earlier, $later, $member, $this->registrationOf($later, $member)];
    }

    /**
     * The task list's item of a registration, while it is one.
     *
     * @param  Registration  $registration  The registration.
     */
    private function item(Registration $registration): ?TaskFact
    {
        return $this->app->make(CertificationNotEarnedTaskList::class)->find($registration->publicId());
    }

    /**
     * Give a person a certification from today.
     *
     * @param  Person  $person  Who.
     * @param  Certification  $certification  What.
     */
    private function hold(Person $person, Certification $certification): void
    {
        $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($person, $certification, $this->app->make(MembershipDays::class)->today()));
    }
}
