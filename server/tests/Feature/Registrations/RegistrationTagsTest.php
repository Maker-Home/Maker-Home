<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of a registration take its tag (docs/design.md API-26, EVT-3, EVT-9, EVT-31), the clock stopped,
 * and those of a check-in and of a place on a waitlist take theirs: a check-in's is its row's in its session's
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
        Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInTabletCreate, Permission::EventsCheckInTabletDelete, Permission::EventsCheckInTabletView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsRegistrationView, Permission::EventsSessionPurchaseView, Permission::EventsSessionWaitlistEntryView, Permission::EventsRegistrationCancel, Permission::EventsSessionWaitlistEntryDelete, Permission::MembersPersonView, Permission::MembersPersonPhotoView,
    ];

    public function test_each_write_of_a_registration_a_check_in_and_a_place_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        $this->freezeTime();
        $session = $this->aClass(1);
        $full = $this->membersClass(1, 0);
        $this->registered($full);
        // A class takes no registration once it starts, so each write's registration is made before.
        $registrations = array_map(fn (int $one): Registration => $this->registered($session), range(1, 5));
        $this->travelTo(CarbonImmutable::instance($session->starts_at)->addMinutes(5));
        [, $as] = $this->signedIn(self::ADMIN);

        $this->assertStaleRefusedAndCurrentTakenAsSent($this->writes($session, $full, $registrations, $as), $as);
    }

    public function test_a_places_position_is_worked_out_from_the_places_before_it_and_leaves_the_tag(): void
    {
        $this->freezeTime();
        [, $as] = $this->signedIn(self::ADMIN);
        $full = $this->membersClass(1, 0);
        $this->registered($full);
        $first = $this->joined($full);
        $second = $this->joined($full);
        $read = '/api/v1/sessionWaitlistEntries/'.$second;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);

        $this->callOperationFromRead('DELETE', '/api/v1/sessionWaitlistEntries/'.$first, headers: $as)->assertStatus(200);

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertSame([2, 1], [$before->json('position'), $after->json('position')], 'The place before it left.');
        $this->assertSame($before->json('etag'), $after->json('etag'));
    }

    /**
     * Each guarded write of a registration, a check-in and a place on a waitlist, on a record of its own.
     *
     * @param  Session  $session  A class that has started.
     * @param  Session  $full  A class with no seat left, which takes places on its waitlist.
     * @param  list<Registration>  $registrations  Registrations for the class, one for each write that needs one.
     * @param  array<string, string>  $as  The admin who makes them.
     * @return array<string, \Closure(): array{method: string, uri: string, body: ?array<string, mixed>, meanwhile: \Closure(): void, stored: \Closure(): mixed, answersRecord?: bool}>
     */
    private function writes(Session $session, Session $full, array $registrations, array $as): array
    {
        $ofRegistration = fn (Registration $registration, string $method, string $suffix, ?array $body, bool $answersRecord): array => [
            'method' => $method,
            'uri' => '/api/v1/registrations/'.$registration->public_id.$suffix,
            'body' => $body,
            'meanwhile' => function () use ($registration): void {
                $this->rename($registration->person_id);
            },
            'stored' => static fn (): array => [(array) DB::table('registrations')->where('id', $registration->id)->first(), DB::table('check_ins')->where('registration_id', $registration->id)->count()],
            'answersRecord' => $answersRecord,
        ];
        $next = static function () use (&$registrations): Registration {
            $registration = array_shift($registrations);
            if ($registration === null) {
                throw new \LogicException('Each write that needs a registration is given one.');
            }

            return $registration;
        };
        $checkedIn = function () use ($session, $as, $next): array {
            $registration = $next();

            return [$registration, (string) $this->checkIn($session, $registration, $as)->assertStatus(201)->json('id')];
        };
        $ofCheckIn = function (string $method, ?array $body, bool $answersRecord) use ($checkedIn): array {
            [$registration, $checkIn] = $checkedIn();

            return [
                'method' => $method,
                'uri' => '/api/v1/checkIns/'.$checkIn,
                'body' => $body,
                'meanwhile' => function () use ($registration): void {
                    $this->rename($registration->person_id);
                },
                'stored' => static fn (): mixed => DB::table('check_ins')->where('public_id', $checkIn)->first(),
                'answersRecord' => $answersRecord,
            ];
        };

        return [
            'cancelRegistration' => fn (): array => $ofRegistration($next(), 'POST', '/cancel', ['reason' => 'The person asked.'], false),
            // A mark of completion answers the roster's row, a shape of the registration other than the read a
            // client of the admin finds first; that it answers the row's new tag is held by CompletionTagTest.
            'setRegistrationCompletion' => fn (): array => $ofRegistration($checkedIn()[0], 'PUT', '/completion', ['status' => 'completed'], false),
            'clearRegistrationCompletion' => function () use ($checkedIn, $ofRegistration, $as): array {
                [$registration] = $checkedIn();
                $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$registration->public_id.'/completion', ['status' => 'completed'], $as)->assertStatus(200);

                return $ofRegistration($registration, 'DELETE', '/completion', null, false);
            },
            'changeCheckIn' => fn (): array => $ofCheckIn('PATCH', ['late' => true], true),
            'removeCheckIn' => fn (): array => $ofCheckIn('DELETE', null, false),
            'leaveSessionWaitlist' => function () use ($full): array {
                $id = $this->joined($full);
                $person = (int) DB::table('session_waitlist_entries')->where('public_id', $id)->value('person_id');

                return [
                    'method' => 'DELETE',
                    'uri' => '/api/v1/sessionWaitlistEntries/'.$id,
                    'body' => null,
                    'meanwhile' => function () use ($person): void {
                        $this->rename($person);
                    },
                    'stored' => static fn (): mixed => DB::table('session_waitlist_entries')->where('public_id', $id)->first(),
                ];
            },
        ];
    }

    /**
     * A member's place on a session's waitlist, joined as they join it.
     *
     * @param  Session  $full  The class, with no seat left.
     * @return string The place's id.
     */
    private function joined(Session $full): string
    {
        [, $member] = $this->signedIn(person: $this->member(null));

        return (string) $this->callOperation('POST', '/api/v1/sessions/'.$full->public_id.'/waitlistEntries', [], [...$member, 'Idempotency-Key' => 'join-'.$this->unknownId()->value])->assertStatus(201)->json('id');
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
