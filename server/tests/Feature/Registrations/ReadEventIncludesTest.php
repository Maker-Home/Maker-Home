<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The read of an event takes `include` (docs/design.md API-25, R577, R579, EVT-9): who is registered for it, the
 * first page of its roster, which listEventRegistrations goes on from; given to a caller who reads every roster and
 * to an instructor of the class through the relationship, and left out of everything for a member and a visitor; a
 * call without `include` carries none of the three fields; and an answer with them is not stored.
 */
final class ReadEventIncludesTest extends AttendanceTestCase
{
    public function test_a_caller_who_reads_the_roster_is_given_its_first_page_and_a_call_without_include_carries_none_of_the_three_fields(): void
    {
        $event = $this->rostered();
        [, $as] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventRosterView, Permission::MembersPersonView]);

        $plain = $this->read($event, $as)->assertStatus(200);
        $response = $this->read($event, $as, 'registrations')->assertStatus(200);
        $list = $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations?returnTotalSize=true&limit=50', headers: $as)->assertStatus(200);

        $this->assertSame(['registrations'], $response->json('includable'));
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
        $event = $this->rostered();
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        [, $asMember] = $this->signedIn(person: $this->member(null));

        $taught = $this->read($event, $asTeacher, 'registrations')->assertStatus(200);
        $member = $this->read($event, $asMember, 'registrations')->assertStatus(200);
        $visitor = $this->read($event, [], 'registrations')->assertStatus(200);

        $this->assertCount(2, (array) $taught->json('included.registrations.items'));
        foreach (['member' => $member, 'visitor' => $visitor] as $who => $response) {
            $this->assertSame([[], [], []], [$response->json('includable'), (array) $response->json('included'), $response->json('includeWaiting')], "A {$who} is offered none.");
        }
    }

    public function test_a_name_the_event_does_not_declare_is_malformed(): void
    {
        $this->read($this->rostered(), [], 'messages')->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['include']]]);
    }

    /**
     * A published class with two people registered.
     */
    private function rostered(): Event
    {
        $event = $this->aClass();
        $this->registered($event);
        $this->registered($event);

        return $event;
    }

    /**
     * Read an event, with `include` where it is given.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $headers  Who calls; none for a visitor.
     * @param  ?string  $include  What `include` sends; null sends none.
     * @return TestResponse<Response>
     */
    private function read(Event $event, array $headers, ?string $include = null): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/events/'.$event->public_id.($include === null ? '' : '?include='.$include), headers: $headers);
    }
}
