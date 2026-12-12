<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Contracts\People\GuardianshipRepository;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventRepository;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Who is given the links an event lists of its own (docs/design.md EVT-11, CNT-1): the full set, as who is shown
 * is. A person whose registration for the event is confirmed and not canceled, the guardian of such a person under
 * 18, the people named to teach it and a caller who reads every event are each given them, on the event's read and
 * on a row of a person's registrations, and `yours.maySetLinks` says whether the caller may set them; a visitor, a
 * member not registered, a person whose registration is canceled and a key that does not read every event are given
 * none, the field left out of the event and null on the registration. Once the event is canceled, only a caller who
 * reads every event is given them. A page of events reads the links of three in the statements of one.
 */
final class EventLinksReadersTest extends InstructorClassActsTestCase
{
    /** The links the event lists. */
    private const array LINKS = [
        ['title' => 'Slides', 'address' => 'https://slides.example.com/open-night'],
        ['title' => 'Safety video', 'address' => 'https://video.example.com/watch/open-night'],
    ];

    public function test_the_people_registered_their_guardian_its_instructors_and_whoever_reads_every_event_are_given_the_links_and_nobody_else(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->setLinks($event, self::LINKS, $admin)->assertStatus(200);
        $registrant = $this->member(null);
        $this->registered($event, $registrant);
        $guardian = $this->people->withSignIn(42);
        $minor = $this->people->person(15);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(GuardianshipRepository::class)->add($guardian, $minor));
        $this->registrations->registered($event, $minor, registrar: $guardian);
        $canceled = $this->member(null);
        $this->registrations->canceled($this->registered($event, $canceled), $canceled);
        $stranger = $this->member(null);

        $given = [
            'the person registered' => $this->signedIn(person: $registrant)[1],
            'the guardian of a registrant under 18' => $this->signedIn(person: $guardian)[1],
            'its instructor' => $this->signedIn(person: $teacher)[1],
            'whoever reads every event' => $admin,
            'a key that reads every event' => KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::EventsEventView, Permission::EventsEventPublisherView])),
        ];
        foreach ($given as $who => $as) {
            $this->read($event, $as)->assertJsonPath('links', self::LINKS);
        }
        $notGiven = [
            'a visitor' => [],
            'a member not registered' => $this->signedIn(person: $stranger)[1],
            'a person whose registration is canceled' => $this->signedIn(person: $canceled)[1],
            'a key that does not read every event' => KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::EventsEventTextEdit])),
        ];
        foreach ($notGiven as $who => $as) {
            $this->assertArrayNotHasKey('links', (array) $this->read($event, $as)->json(), $who);
        }

        // A row of a person's registrations, as the portal lists it.
        $this->assertSame(self::LINKS, $this->rowLinks($registrant, $this->signedIn(person: $registrant)[1], $event));
        $this->assertSame(self::LINKS, $this->rowLinks($minor, $this->signedIn(person: $guardian)[1], $event), 'The guardian, on the child\'s list.');
        $this->assertNull($this->rowLinks($canceled, $this->signedIn(person: $canceled)[1], $event), 'A registration canceled.');

        $this->read($event, $given['its instructor'])->assertJsonPath('yours.maySetLinks', true);
        $this->read($event, $given['the person registered'])->assertJsonPath('yours.maySetLinks', false);
    }

    public function test_once_the_event_is_canceled_only_whoever_reads_every_event_is_given_its_links(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->setLinks($event, self::LINKS, $admin)->assertStatus(200);
        $registrant = $this->member(null);
        $this->registered($event, $registrant);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventRepository::class)->cancel($event, 'The room flooded.'));

        foreach (['the person registered' => $registrant, 'its instructor' => $teacher] as $who => $person) {
            $read = $this->read($event, $this->signedIn(person: $person)[1]);
            $this->assertArrayNotHasKey('links', (array) $read->json(), $who);
            $this->assertFalse((bool) $read->json('yours.maySetLinks'), $who);
        }
        $this->read($event, $admin)->assertJsonPath('links', self::LINKS);
    }

    public function test_a_page_of_events_reads_the_links_of_three_in_the_statements_of_one(): void
    {
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $page = function () use ($admin): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                // This test's own category alone, so the page is its events whatever else the run has made.
                $items = (array) $this->callOperation('GET', '/api/v1/events?state=draft,published,private,canceled&limit=50&categoryId='.$this->category->id, headers: $admin)->assertStatus(200)->json('items');

                return [$items, count(array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains((string) $query['query'], 'event_links')))];
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        };
        $add = function (int $day) use ($admin): void {
            [$event] = $this->taughtEvent($day);
            $this->setLinks($event, self::LINKS, $admin)->assertStatus(200);
        };
        $add(10);
        [, $one] = $page();
        $add(11);
        $add(12);
        [$items, $three] = $page();
        $this->assertCount(3, array_filter($items, static fn (mixed $item): bool => is_array($item) && ($item['links'] ?? []) === self::LINKS));
        $this->assertSame($one, $three, 'Three events\' links cost what one\'s do.');
    }

    /**
     * Read an event by its id, as a caller.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $as  The caller's headers; none for a visitor.
     * @return TestResponse<Response>
     */
    private function read(Event $event, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200);
    }

    /**
     * The links on the row of a person's registrations for an event, as the portal lists them.
     *
     * @param  Person  $person  Whose list.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  Event  $event  The event.
     * @return ?array<mixed> The row's `links`.
     */
    private function rowLinks(Person $person, array $as, Event $event): ?array
    {
        $items = (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/eventRegistrations', headers: $as)->assertStatus(200)->json('items');
        foreach ($items as $item) {
            if (is_array($item) && $item['event']['id'] === $event->public_id) {
                $this->assertArrayHasKey('links', $item);

                return is_array($item['links']) ? $item['links'] : null;
            }
        }
        $this->fail('The list holds no registration for the event.');
    }
}
