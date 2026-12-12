<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\HardwareType;
use App\Http\Requests\Registrations\CheckInRegistrationRequest;
use App\Http\Requests\Registrations\SearchEventRegistrationsRequest;
use App\Models\Events\Event;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventRepository;
use App\Services\Hardware\HardwareService;
use App\Support\ActedBy;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\Hardware\BuildingNetwork;
use Tests\Support\Hardware\DeviceKeys;

/**
 * The base of the tests of a check-in tablet (docs/design.md HW-11, EVT-9, AGR-5): a class that asks the
 * agreement with its instructor and people registered, and tablets added and set up through the hardware's own
 * service, pointed, released and called with through the API. A tablet's key works from the addresses the
 * tests call from.
 */
abstract class CheckInTabletTestCase extends SignatureRequestsTestCase
{
    /** The addresses this base's tests call from, one of each test's own. */
    private const string TEST_ADDRESSES = '2001:db8:17::/48';

    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [CheckInRegistrationRequest::class, SearchEventRegistrationsRequest::class];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        BuildingNetwork::allowLoopback(self::TEST_ADDRESSES);
    }

    /**
     * Call an operation, as the base class does, forgetting the form requests the call bound.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A class that asks the agreement, a person who teaches it, a member and a nonmember registered for it who
     * are not current in a newer agreement, the clock at its meeting's start.
     *
     * @param  list<Person>  $others  More people registered for it, after those two.
     * @return array{event: Event, teacher: array<string, string>, teacherPerson: Person, registrations: list<Registration>, people: list<Person>, meetingId: string}
     */
    protected function classAtItsStart(array $others = []): array
    {
        return $this->classesAtTheirStart(1, $others)[0];
    }

    /**
     * Classes as {@see classAtItsStart()} makes one, all starting at the same moment, the clock at it, and
     * each instructor signed in then.
     *
     * @param  int  $count  How many.
     * @param  list<Person>  $others  More people registered for the first, after its two.
     * @return list<array{event: Event, teacher: array<string, string>, teacherPerson: Person, registrations: list<Registration>, people: list<Person>, meetingId: string}>
     */
    protected function classesAtTheirStart(int $count, array $others = []): array
    {
        $start = $this->at(3);
        $made = [];
        foreach (range(1, $count) as $index) {
            $event = $this->eventWithAgeLines([], $start, agreementsAsked: true);
            $teacher = $this->people->withSignIn();
            $this->teach($event, [$teacher]);
            $people = [$this->member(null), $this->people->person(), ...($index === 1 ? $others : [])];
            $registrations = array_map(fn (Person $person): Registration => $this->registered($event, $person), $people);
            $made[] = ['event' => $event, 'teacherPerson' => $teacher, 'registrations' => $registrations, 'people' => $people];
        }
        $this->newAgreement();
        $this->travelTo($start);
        $classes = [];
        foreach ($made as $class) {
            [, $as] = $this->signedIn(person: $class['teacherPerson']);
            $classes[] = [...$class, 'teacher' => $as, 'meetingId' => $this->meetings($class['event'])[0]->public_id];
        }

        return $classes;
    }

    /**
     * A piece of hardware of a type added through the hardware's own service, located nowhere, and set up
     * with a key tied to it, given its type's preset: its record and its key's text.
     *
     * @param  HardwareType  $type  Its type.
     * @return array{hardware: Hardware, key: string}
     */
    protected function hardwareOf(HardwareType $type = HardwareType::CheckInTablet): array
    {
        $adder = $this->people->person();
        $hardware = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), function () use ($type, $adder): Hardware {
            $added = $this->app->make(HardwareService::class)->add(ucfirst($type->value).' '.bin2hex(random_bytes(3)), $type, ActedBy::person($adder));
            $this->assertInstanceOf(Hardware::class, $added);

            return $added;
        });

        return ['hardware' => $hardware, 'key' => DeviceKeys::make($this->app, $hardware, $adder->publicId())->text->text()];
    }

    /**
     * The headers of a call by a piece of hardware's key alone.
     *
     * @param  array{hardware: Hardware, key: string}  $hardware  The piece.
     * @return array<string, string>
     */
    protected function asHardware(array $hardware): array
    {
        return ['MH-Integration-Key' => $hardware['key'], 'Idempotency-Key' => 'tablet-'.bin2hex(random_bytes(8))];
    }

    /**
     * The row of the key a piece of hardware holds now.
     *
     * @param  array{hardware: Hardware, key: string}  $hardware  The piece.
     */
    protected function keyOf(array $hardware): IntegrationKey
    {
        return $this->stored(IntegrationKey::class)->where('hardware_id', $hardware['hardware']->id)->whereNull('revoked_at')->sole();
    }

    /**
     * Point a tablet at a class, as a caller.
     *
     * @param  Event  $event  The class.
     * @param  string  $hardwareId  The tablet's id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function point(Event $event, string $hardwareId, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/checkInTablets', ['hardwareId' => $hardwareId], $as);
    }

    /**
     * Release a tablet from a class, as a caller.
     *
     * @param  Event  $event  The class.
     * @param  string  $hardwareId  The tablet's id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function release(Event $event, string $hardwareId, array $as): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/events/'.$event->public_id.'/checkInTablets/'.$hardwareId, null, $as);
    }

    /**
     * Search a class's registrations by a typed name, as a caller.
     *
     * @param  Event  $event  The class.
     * @param  string  $name  What was typed.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function search(Event $event, string $name, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrationSearch?name='.rawurlencode($name), null, $as);
    }

    /**
     * Cancel a class through the events part's own service.
     *
     * @param  Event  $event  The class.
     */
    protected function cancelClass(Event $event): void
    {
        $canceled = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(EventRepository::class)->cancel($event, 'The room is closed.'));
        $this->assertInstanceOf(Event::class, $canceled);
    }

    /**
     * The last word of a person's display name, which nobody else's holds.
     *
     * @param  Person  $person  The person.
     */
    protected function tailOf(Person $person): string
    {
        $words = explode(' ', $person->display_name);

        return (string) end($words);
    }
}
