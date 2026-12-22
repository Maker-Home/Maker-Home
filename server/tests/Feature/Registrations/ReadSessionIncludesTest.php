<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\PayArrangements;
use App\Support\InstructorPay\PayTerms;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The read of an event takes `include` (docs/design.md API-25, R577, R579, EVT-9, POR-12): who is registered for it,
 * the first page of its roster with each person's check-in, which listSessionRegistrations goes on from, and the
 * first pages of its time entries, its walk-in codes and its signature requests, each as its own list answers it;
 * each given under its list's permission, to a caller who holds it by a role and to an instructor of the class
 * through the relationship, and left out of everything for a member and a visitor; a call without `include`
 * carries none of the three fields, the session the same and its tag unchanged with them; and an answer with them
 * is not stored.
 */
final class ReadSessionIncludesTest extends AttendanceTestCase
{
    public function test_a_caller_who_reads_the_roster_is_given_its_first_page_and_a_call_without_include_carries_none_of_the_three_fields(): void
    {
        $session = $this->rostered();
        [, $as] = $this->signedIn([Permission::EventsSessionView, Permission::EventsRosterView, Permission::MembersPersonView]);

        $plain = $this->read($session, $as)->assertStatus(200);
        $response = $this->read($session, $as, 'registrations')->assertStatus(200);
        $list = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations?returnTotalSize=true&limit=50', headers: $as)->assertStatus(200);

        $this->assertSame(['registrations', 'walkInCodes', 'signatureRequests'], $response->json('includable'), 'The roster\'s parts, and not the times, which the role does not read.');
        $this->assertSame([], $response->json('includeWaiting'));
        $this->assertCount(2, (array) $response->json('included.registrations.items'));
        $this->assertSame([$list->json('items'), $list->json('nextCursor'), $list->json('totalSize')], [$response->json('included.registrations.items'), $response->json('included.registrations.nextCursor'), $response->json('included.registrations.totalSize')], 'The registrations are their list\'s first page, with its total.');
        foreach (['included', 'includable', 'includeWaiting'] as $field) {
            $this->assertArrayNotHasKey($field, (array) $plain->json(), "The read without include carries no {$field}.");
        }
        $this->assertSame((array) $plain->json(), array_diff_key((array) $response->json(), array_flip(['included', 'includable', 'includeWaiting'])), 'The event is the same with includes.');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_an_instructor_of_the_class_is_given_them_by_the_relationship_and_a_member_and_a_visitor_are_offered_none(): void
    {
        $session = $this->rostered();
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        [, $asMember] = $this->signedIn(person: $this->member(null));

        $taught = $this->read($session, $asTeacher, 'registrations')->assertStatus(200);
        $member = $this->read($session, $asMember, 'registrations')->assertStatus(200);
        $visitor = $this->read($session, [], 'registrations')->assertStatus(200);

        $this->assertCount(2, (array) $taught->json('included.registrations.items'));
        foreach (['member' => $member, 'visitor' => $visitor] as $who => $response) {
            $this->assertSame([[], [], []], [$response->json('includable'), (array) $response->json('included'), $response->json('includeWaiting')], "A {$who} is offered none.");
        }
    }

    public function test_an_instructor_reads_the_class_with_every_part_the_card_draws_each_as_its_list_answers_it(): void
    {
        $session = $this->aClass();
        $here = $this->registered($session);
        $this->registered($session);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->assertTrue($this->app->make(PayArrangements::class)->setForSession($session, new PayTerms(PayArrangementType::Hourly, $this->money(2500), hours: PaidHours::Taught), null));
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $this->checkIn($session, $here, $as)->assertStatus(201);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/walkInCodes', null, [...$as, 'Idempotency-Key' => 'walk-in-'.self::idempotencyKey()])->assertStatus(201);
        $every = 'registrations,timeEntries,walkInCodes,signatureRequests';

        $plain = $this->read($session, $as)->assertStatus(200);
        $response = $this->read($session, $as, $every)->assertStatus(200);

        $this->assertSame([...explode(',', $every), 'checkInTablets'], $response->json('includable'), 'And the check-in tablets, which an instructor of the class points at it.');
        foreach (['registrations' => 50, 'timeEntries' => 10, 'walkInCodes' => 10, 'signatureRequests' => 50] as $name => $size) {
            $list = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/'.$name.'?returnTotalSize=true&limit='.$size, headers: $as)->assertStatus(200);
            $this->assertSame([$list->json('items'), $list->json('nextCursor'), $list->json('totalSize')], [$response->json('included.'.$name.'.items'), $response->json('included.'.$name.'.nextCursor'), $response->json('included.'.$name.'.totalSize')], "The {$name} are their list's first page.");
        }
        $this->assertCount(1, (array) $response->json('included.timeEntries.items'), 'The instructor\'s own entry.');
        $this->assertCount(1, (array) $response->json('included.walkInCodes.items'));
        $rows = array_column((array) $response->json('included.registrations.items'), 'checkIn', 'id');
        $this->assertIsString($rows[$here->public_id]['checkedInAt'] ?? null, 'The person checked in carries their check-in.');
        $this->assertSame((array) $plain->json(), array_diff_key((array) $response->json(), array_flip(['included', 'includable', 'includeWaiting'])), 'The session and its tag are the same with every include.');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_a_name_the_event_does_not_declare_is_malformed(): void
    {
        $this->read($this->rostered(), [], 'messages')->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['include']]]);
    }

    /**
     * A published session with two people registered.
     */
    private function rostered(): Session
    {
        $session = $this->aClass();
        $this->registered($session);
        $this->registered($session);

        return $session;
    }

    /**
     * Read a session, with `include` where it is given.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $headers  Who calls; none for a visitor.
     * @param  ?string  $include  What `include` sends; null sends none.
     * @return TestResponse<Response>
     */
    private function read(Session $session, array $headers, ?string $include = null): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.($include === null ? '' : '?include='.$include), headers: $headers);
    }
}
