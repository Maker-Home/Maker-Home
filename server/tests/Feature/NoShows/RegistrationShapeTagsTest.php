<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;

/**
 * A registration is given to clients in several shapes, and each of its writes takes the tag of any shape its
 * caller is given (docs/design.md API-26, EVT-3, EVT-10, EVT-21): its read, its item of its person's
 * registrations, its item of its event's roster, its row of its person's no-shows, and its event's `yours`,
 * which carries the read. From each shape a write is refused without a tag and from a tag another's change
 * moved past, with nothing written, and taken from the shape's tag now, with no read of the registration
 * between. A tag is taken only where its own shape is unchanged for the caller, and a summary's never is.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class RegistrationShapeTagsTest extends NoShowAppealsTestCase
{
    /** What the admin who decides no-shows holds. */
    private const array DECIDING = [
        Permission::EventsEventRegistrationClearNoShowExcuse, Permission::EventsEventRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd, Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView,
    ];

    /** What the admin who cancels from the roster holds: not the registration's read. */
    private const array ROSTER = [
        Permission::EventsEventRosterView, Permission::EventsEventRegistrationCancel, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView,
    ];

    public function test_each_write_is_taken_from_each_shape_its_caller_is_given_with_no_read_between(): void
    {
        $this->freezeTime();
        foreach ($this->cases() as $name => $make) {
            $case = $make();
            $stored = static fn (): mixed => DB::table('event_registrations')->where('id', $case['registration']->id)->first();
            $send = fn (array $headers): TestResponse => $this->callOperation($case['method'], $case['uri'], $case['body'], [...$case['as'], ...$headers]);
            $before = $stored();

            $missing = $send([]);
            $this->assertSame([428, 'ifMatchNeeded'], [$missing->getStatusCode(), $missing->json('error.code')], $name);
            $this->assertEquals($before, $stored(), "{$name}: nothing is written without a tag");
            $stale = ($case['tag'])();
            ($case['meanwhile'])();
            $this->assertNotSame($stale, ($case['tag'])(), "{$name}: the change meanwhile moves the shape's tag");
            $moved = $stored();
            $entries = DB::table('audit_entries')->count();
            $refused = $send(['If-Match' => $stale]);
            $this->assertSame([412, 'changedSinceRead'], [$refused->getStatusCode(), $refused->json('error.code')], $name);
            $this->assertEquals($moved, $stored(), "{$name}: a stale tag writes nothing");
            $this->assertSame($entries, DB::table('audit_entries')->count(), "{$name}: a stale tag writes no audit entry");

            $taken = $send(['If-Match' => ($case['tag'])()]);
            $this->assertSame(200, $taken->getStatusCode(), "{$name} is taken from the shape's tag: ".$taken->getContent());
            $this->assertNotEquals($moved, $stored(), "{$name} writes");
        }
    }

    public function test_a_change_seen_only_in_the_roster_refuses_the_rows_old_tag_and_takes_the_reads(): void
    {
        $this->freezeTime();
        $class = $this->aClass();
        $registration = $this->registered($class);
        $meeting = $this->meetings($class)[0];
        $this->travelTo($meeting->starts_at);
        $as = $this->admin();
        $this->checkIn($class, $registration, $meeting, $as)->assertStatus(201);
        $read = $this->readTag($registration, $as);
        $row = $this->rosterTag($class, $registration, $as);
        $path = '/api/v1/eventRegistrations/'.$registration->public_id.'/completion';

        // Marked completed before the attendance is submitted: the roster shows it, the read does not yet.
        $this->callOperation('PUT', $path, [], [...$as, 'If-Match' => $row])->assertStatus(200);
        $this->assertSame($read, $this->readTag($registration, $as), 'The read is as it was.');
        $this->assertNotSame($row, $this->rosterTag($class, $registration, $as), 'The roster moved.');

        $this->callOperation('DELETE', $path, null, [...$as, 'If-Match' => $row])->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->value('completed_at'), 'The old row tag clears nothing.');
        $this->callOperation('DELETE', $path, null, [...$as, 'If-Match' => $read])->assertStatus(200);
        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->value('completed_at'));
    }

    public function test_a_summarys_tag_is_never_taken(): void
    {
        $this->freezeTime();
        [$person, $registration] = $this->missedOne();
        [, $as] = $this->signedIn(self::DECIDING);
        $row = $this->noShowRow($person, $registration, $as);
        $summary = (string) ($row['registration']['etag'] ?? '');
        $this->assertNotSame('', $summary, 'The no-show names its registration by a summary that carries a tag.');

        $this->callOperation('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/excuseNoShow', ['reason' => 'The class moved.'], [...$as, 'If-Match' => $summary])
            ->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');

        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->value('no_show_excused_at'));
    }

    /**
     * Each write with each shape its caller is given, each on a registration of its own: the write, who makes
     * it, how the shape's tag is found now, and a change of another's that moves that shape.
     *
     * @return array<string, \Closure(): array{registration: Registration, method: string, uri: string, body: ?array<string, mixed>, as: array<string, string>, tag: \Closure(): string, meanwhile: \Closure(): void}>
     */
    private function cases(): array
    {
        $coming = function (): array {
            $person = $this->member();
            $class = $this->aClass(4);

            return [$person, $class, $this->registered($class, $person), $this->signedIn(person: $person)[1]];
        };
        $cancel = static fn (Registration $registration, array $as, \Closure $tag, \Closure $meanwhile, ?array $body = null): array => [
            'registration' => $registration, 'method' => 'POST', 'uri' => '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel',
            'body' => $body ?? [], 'as' => $as, 'tag' => $tag, 'meanwhile' => $meanwhile,
        ];
        $ofNoShow = static fn (Registration $registration, string $method, string $suffix, ?array $body, array $as, \Closure $tag, \Closure $meanwhile): array => [
            'registration' => $registration, 'method' => $method, 'uri' => '/api/v1/eventRegistrations/'.$registration->public_id.$suffix,
            'body' => $body, 'as' => $as, 'tag' => $tag, 'meanwhile' => $meanwhile,
        ];

        return [
            'cancelEventRegistration from yours' => function () use ($coming, $cancel): array {
                [$person, $class, $registration, $as] = $coming();

                return $cancel($registration, $as, fn (): string => $this->yoursTag($class, $as), function () use ($person): void {
                    $this->rename($person);
                });
            },
            'cancelEventRegistration from the person\'s registrations' => function () use ($coming, $cancel): array {
                [$person, , $registration, $as] = $coming();

                return $cancel($registration, $as, fn (): string => $this->listTag($person, $registration, $as), function () use ($person): void {
                    $this->rename($person);
                });
            },
            'cancelEventRegistration from the roster' => function () use ($coming, $cancel): array {
                [$person, $class, $registration] = $coming();
                [, $as] = $this->signedIn(self::ROSTER);

                return $cancel($registration, $as, fn (): string => $this->rosterTag($class, $registration, $as), function () use ($person): void {
                    $this->rename($person);
                }, ['reason' => 'The person asked.']);
            },
            'acknowledgeNoShow from yours' => function () use ($ofNoShow): array {
                [$person, $registration] = $this->missedOne();
                [, $as] = $this->signedIn(person: $person);
                $class = $this->stored(Event::class)->whereKey($registration->event_id)->sole();

                return $ofNoShow($registration, 'POST', '/acknowledgeNoShow', null, $as, fn (): string => $this->yoursTag($class, $as), function () use ($person): void {
                    $this->rename($person);
                });
            },
            'acknowledgeNoShow from the person\'s registrations' => function () use ($ofNoShow): array {
                [$person, $registration] = $this->missedOne();
                [, $as] = $this->signedIn(person: $person);

                return $ofNoShow($registration, 'POST', '/acknowledgeNoShow', null, $as, fn (): string => $this->listTag($person, $registration, $as), function () use ($person): void {
                    $this->rename($person);
                });
            },
            'excuseNoShow from the person\'s no-shows' => function () use ($ofNoShow): array {
                [$person, $registration] = $this->missedOne();
                [, $as] = $this->signedIn(self::DECIDING);

                return $ofNoShow($registration, 'POST', '/excuseNoShow', ['reason' => 'The class moved.'], $as, fn (): string => (string) $this->noShowRow($person, $registration, $as)['etag'], function () use ($registration): void {
                    $this->acknowledged($registration);
                });
            },
            'clearNoShowExcuse from the person\'s no-shows' => function () use ($ofNoShow): array {
                [$person, $registration] = $this->missedOne();
                [, $as] = $this->signedIn(self::DECIDING);
                $this->excuse($registration, $this->member());

                return $ofNoShow($registration, 'POST', '/clearNoShowExcuse', null, $as, fn (): string => (string) $this->noShowRow($person, $registration, $as)['etag'], function () use ($registration): void {
                    $this->acknowledged($registration);
                });
            },
        ];
    }

    /**
     * The tag of a registration's read, as the caller is given it.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function readTag(Registration $registration, array $as): string
    {
        return (string) $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $as)->assertStatus(200)->json('etag');
    }

    /**
     * The tag of the registration the caller holds for an event, as its `yours` carries it.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function yoursTag(Event $event, array $as): string
    {
        return (string) $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->json('yours.registration.etag');
    }

    /**
     * The tag of a registration's item of its person's registrations, as the caller is given it.
     *
     * @param  Person  $person  The person.
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function listTag(Person $person, Registration $registration, array $as): string
    {
        return (string) $this->itemOf('/api/v1/people/'.$person->public_id.'/eventRegistrations?limit=200', static fn (array $item): bool => ($item['id'] ?? null) === $registration->public_id, $as)['etag'];
    }

    /**
     * The tag of a registration's item of its event's roster, as the caller is given it.
     *
     * @param  Event  $event  The event.
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function rosterTag(Event $event, Registration $registration, array $as): string
    {
        return (string) $this->itemOf('/api/v1/events/'.$event->public_id.'/registrations?limit=200', static fn (array $item): bool => ($item['id'] ?? null) === $registration->public_id, $as)['etag'];
    }

    /**
     * A registration's row of its person's no-shows, as the caller is given it.
     *
     * @param  Person  $person  The person.
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<mixed>
     */
    private function noShowRow(Person $person, Registration $registration, array $as): array
    {
        return $this->itemOf('/api/v1/people/'.$person->public_id.'/noShows?limit=200', static fn (array $item): bool => is_array($item['registration'] ?? null) && ($item['registration']['id'] ?? null) === $registration->public_id, $as);
    }

    /**
     * The one item of a list's first page that is the record's.
     *
     * @param  string  $list  The list's path.
     * @param  \Closure(array<mixed>): bool  $isRecord  Whether an item is the record's.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<mixed>
     */
    private function itemOf(string $list, \Closure $isRecord, array $as): array
    {
        $items = array_values(array_filter((array) $this->callOperation('GET', $list, headers: $as)->assertStatus(200)->json('items'), static fn (mixed $item): bool => is_array($item) && $isRecord($item)));
        $this->assertCount(1, $items, 'The list gives the caller the record.');

        return $items[0];
    }

    /**
     * Mark a no-show acknowledged by hand, as its person's press elsewhere would, so its shapes move.
     *
     * @param  Registration  $registration  The registration.
     */
    private function acknowledged(Registration $registration): void
    {
        DB::transaction(function () use ($registration): void {
            $stored = $this->stored(Registration::class)->whereKey($registration->id)->sole();
            $stored->no_show_acknowledged_at = CarbonImmutable::now();
            $stored->no_show_acknowledged_by_person_id = $stored->person_id;
            $stored->save();
        });
    }

    /**
     * Rename a person, as another admin would, so the records that name them move their tags.
     *
     * @param  Person  $person  The person.
     */
    private function rename(Person $person): void
    {
        DB::transaction(function () use ($person): void {
            $stored = $this->stored(Person::class)->whereKey($person->id)->firstOrFail();
            $stored->display_name = 'Renamed '.bin2hex(random_bytes(3));
            $stored->save();
        });
    }
}
