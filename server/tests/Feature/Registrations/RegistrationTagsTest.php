<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of a registration take its tag (docs/design.md API-26, EVT-3, EVT-9, EVT-31), the clock stopped,
 * and those of a check-in and of a place on a waitlist take theirs: a check-in's is its row's in its event's
 * check-ins. Each is refused from a tag another's change moved past, with nothing written and no audit entry,
 * and taken from the current one, answering, where it answers the record, its new tag. A place's position,
 * worked out from the places before it, leaves the tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class RegistrationTagsTest extends AttendanceTestCase
{
    use GuardedWrites;

    /** What the admin who makes each write holds. */
    private const array ADMIN = [
        Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInTabletCreate, Permission::EventsCheckInTabletDelete, Permission::EventsCheckInTabletView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventRegistrationView, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView,
        Permission::EventsEventRegistrationCancel, Permission::EventsEventWaitlistEntryDelete, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView,
    ];

    public function test_each_write_of_a_registration_a_check_in_and_a_place_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        $this->freezeTime();
        $class = $this->aClass(1);
        $full = $this->membersClass(1, 0);
        $this->registered($full);
        // A class takes no registration once its meeting starts, so each write's registration is made before.
        $registrations = array_map(fn (int $one): Registration => $this->registered($class), range(1, 5));
        $this->travelTo(CarbonImmutable::instance($this->meetings($class)[0]->starts_at)->addMinutes(5));
        [, $as] = $this->signedIn(self::ADMIN);

        $this->assertStaleRefusedAndCurrentTakenAsSent($this->writes($class, $full, $registrations, $as), $as);
    }

    public function test_a_places_position_is_worked_out_from_the_places_before_it_and_leaves_the_tag(): void
    {
        $this->freezeTime();
        [, $as] = $this->signedIn(self::ADMIN);
        $full = $this->membersClass(1, 0);
        $this->registered($full);
        $first = $this->joined($full);
        $second = $this->joined($full);
        $read = '/api/v1/eventWaitlistEntries/'.$second;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);

        $this->callOperationFromRead('DELETE', '/api/v1/eventWaitlistEntries/'.$first, headers: $as)->assertStatus(200);

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertSame([2, 1], [$before->json('position'), $after->json('position')], 'The place before it left.');
        $this->assertSame($before->json('etag'), $after->json('etag'));
    }

    /**
     * Each guarded write of a registration, a check-in and a place on a waitlist, on a record of its own.
     *
     * @param  Event  $class  A class whose meeting has started.
     * @param  Event  $full  A class with no seat left, which takes places on its waitlist.
     * @param  list<Registration>  $registrations  Registrations for the class, one for each write that needs one.
     * @param  array<string, string>  $as  The admin who makes them.
     * @return array<string, \Closure(): array{method: string, uri: string, body: ?array<string, mixed>, meanwhile: \Closure(): void, stored: \Closure(): mixed, answersRecord?: bool}>
     */
    private function writes(Event $class, Event $full, array $registrations, array $as): array
    {
        $meeting = $this->meetings($class)[0];
        $ofRegistration = fn (Registration $registration, string $method, string $suffix, ?array $body, bool $answersRecord): array => [
            'method' => $method,
            'uri' => '/api/v1/eventRegistrations/'.$registration->public_id.$suffix,
            'body' => $body,
            'meanwhile' => function () use ($registration): void {
                $this->rename($registration->person_id);
            },
            'stored' => static fn (): array => [(array) DB::table('event_registrations')->where('id', $registration->id)->first(), DB::table('event_check_ins')->where('event_registration_id', $registration->id)->count()],
            'answersRecord' => $answersRecord,
        ];
        $next = static function () use (&$registrations): Registration {
            $registration = array_shift($registrations);
            if ($registration === null) {
                throw new \LogicException('Each write that needs a registration is given one.');
            }

            return $registration;
        };
        $checkedIn = function () use ($class, $meeting, $as, $next): array {
            $registration = $next();

            return [$registration, (string) $this->checkIn($class, $registration, $meeting, $as)->assertStatus(201)->json('id')];
        };
        $ofCheckIn = function (string $method, ?array $body, bool $answersRecord) use ($checkedIn): array {
            [$registration, $checkIn] = $checkedIn();

            return [
                'method' => $method,
                'uri' => '/api/v1/eventCheckIns/'.$checkIn,
                'body' => $body,
                'meanwhile' => function () use ($registration): void {
                    $this->rename($registration->person_id);
                },
                'stored' => static fn (): mixed => DB::table('event_check_ins')->where('public_id', $checkIn)->first(),
                'answersRecord' => $answersRecord,
            ];
        };

        return [
            'cancelEventRegistration' => fn (): array => $ofRegistration($next(), 'POST', '/cancellation', ['reason' => 'The person asked.'], false),
            // A mark of completion answers the roster's row, a shape of the registration other than the read a
            // client of the admin finds first; that it answers the row's new tag is held by CompletionTagTest.
            'setRegistrationCompletion' => fn (): array => $ofRegistration($checkedIn()[0], 'PUT', '/completion', [], false),
            'clearRegistrationCompletion' => function () use ($checkedIn, $ofRegistration, $as): array {
                [$registration] = $checkedIn();
                $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/completion', [], $as)->assertStatus(200);

                return $ofRegistration($registration, 'DELETE', '/completion', null, false);
            },
            'changeEventCheckIn' => fn (): array => $ofCheckIn('PATCH', ['late' => true], true),
            'removeEventCheckIn' => fn (): array => $ofCheckIn('DELETE', null, false),
            'leaveEventWaitlist' => function () use ($full): array {
                $id = $this->joined($full);
                $person = (int) DB::table('event_waitlist_entries')->where('public_id', $id)->value('person_id');

                return [
                    'method' => 'DELETE',
                    'uri' => '/api/v1/eventWaitlistEntries/'.$id,
                    'body' => null,
                    'meanwhile' => function () use ($person): void {
                        $this->rename($person);
                    },
                    'stored' => static fn (): mixed => DB::table('event_waitlist_entries')->where('public_id', $id)->first(),
                ];
            },
        ];
    }

    /**
     * A member's place on a class's waitlist, joined as they join it.
     *
     * @param  Event  $full  The class, with no seat left.
     * @return string The place's id.
     */
    private function joined(Event $full): string
    {
        [, $member] = $this->signedIn(person: $this->member(null));

        return (string) $this->callOperation('POST', '/api/v1/events/'.$full->public_id.'/waitlistEntries', [], [...$member, 'Idempotency-Key' => 'join-'.$this->unknownId()->value])->assertStatus(201)->json('id');
    }

    /**
     * Rename a person, as another admin would, so the records that name them move their tags.
     *
     * @param  int  $personKey  The person's row key.
     */
    private function rename(int $personKey): void
    {
        DB::transaction(function () use ($personKey): void {
            $person = $this->stored(Person::class)->whereKey($personKey)->firstOrFail();
            $person->display_name = 'Renamed '.bin2hex(random_bytes(3));
            $person->save();
        });
    }
}
