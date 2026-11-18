<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Certifications\Certification;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Events\EventBook;
use App\Services\Memberships\MembershipDays;
use App\Services\Registrations\CertificationNotEarnedQueue;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Registrations\Registrations;
use App\Support\Queues\QueueFact;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * A certification on its way that was not earned in time (docs/design.md CERT-5, QUE-2, QUE-3): when the
 * earlier class's attendance is submitted without the person's completion they are told, and the later
 * registration is an item of the queue of certifications not earned from that moment; so is one whose
 * class's first meeting starts with the certification not held. It leaves when the certification is
 * granted or the registration is canceled. An admin's registration past the requirement is never an
 * item. The read of a registration says what it rests on and what rests on it.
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
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Registrations::class)->cancel($resting, $member, true, 'Not certified in time.'));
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

    public function test_the_read_of_a_registration_says_what_it_rests_on_and_what_rests_on_it(): void
    {
        [$safety, $earlier, $later, $member, $resting] = $this->resting();
        [, $as] = $this->signedIn(person: $member);
        $seat = $this->registrationOf($earlier, $member);
        $book = $this->app->make(EventBook::class);
        $days = $this->app->make(MembershipDays::class);
        $ends = $book->meetingsOf([$earlier])[$earlier->id][0]->ends_at;

        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$resting->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('restsOn', [['certification' => ['id' => $safety->public_id, 'name' => $safety->name], 'registration' => ['id' => $seat->public_id, 'eventId' => $earlier->public_id, 'eventTitle' => $book->rulesOf($earlier)->title, 'endsOn' => $days->dayOf($ends)]]])
            ->assertJsonPath('heldUp', []);
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$seat->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('restsOn', [])
            ->assertJsonPath('heldUp.0.id', $resting->public_id)->assertJsonPath('heldUp.0.eventId', $later->public_id);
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
     * The queue's item of a registration, while it is one.
     *
     * @param  Registration  $registration  The registration.
     */
    private function item(Registration $registration): ?QueueFact
    {
        return $this->app->make(CertificationNotEarnedQueue::class)->find($registration->publicId());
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
