<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use Illuminate\Support\Facades\DB;

/**
 * The on/off for whether a general event asks agreements, `agreementsAsked` (docs/design.md EVT-1, AGR-4): a
 * general event takes it and answers it. A course has none: every class asks them, answers true, and is never
 * sent it. A course sent it is refused. A change of it is announced by its name.
 */
final class AgreementsAskedTest extends InstructorClassActsTestCase
{
    public function test_a_course_has_none_and_its_class_answers_true(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);

        $this->callOperationFromRead('POST', '/api/v1/courses', ['name' => 'Asks nothing', 'agreementsAsked' => false], $this->keyed($as))->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        [$class] = $this->taughtClass();
        $this->assertArrayNotHasKey('agreementsAsked', (array) $this->callOperation('GET', '/api/v1/courses/'.$this->courseOf($class)->public_id, headers: $as)->assertStatus(200)->json());
        $this->assertTrue($this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $this->signedIn(self::everyPermissionOf([Area::Events]))[1])->assertStatus(200)->json('agreementsAsked'));
    }

    public function test_a_general_event_takes_it_and_a_class_is_refused_it(): void
    {
        [, $as] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $category = $this->ground->category();
        $made = $this->callOperationFromRead('POST', '/api/v1/events', ['title' => 'Open evening', 'categoryIds' => [$category->id], 'agreementsAsked' => false, 'startsAt' => '2030-05-04T18:00:00Z', 'endsAt' => '2030-05-04T20:00:00Z'], $this->keyed($as))->assertStatus(201);
        $this->assertFalse($made->json('agreementsAsked'));

        $course = $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0));
        $this->callOperationFromRead('POST', '/api/v1/events', ['courseId' => $course->id, 'agreementsAsked' => false, 'startsAt' => '2030-05-04T18:00:00Z'], $this->keyed($as))
            ->assertStatus(422)->assertJsonPath('error.code', 'setOnTheCourse')->assertJsonStructure(['error' => ['fields' => ['agreementsAsked']]]);
    }

    public function test_a_change_of_it_is_announced_by_its_name(): void
    {
        $general = $this->eventWithAgeLines([], $this->at(10), agreementsAsked: true);
        [, $as] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $before = DB::table('hook_outbox')->where('name', HookName::EventChanged->value)->max('id') ?? 0;

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$general->public_id, ['agreementsAsked' => false], $as)->assertStatus(200)->assertJsonPath('agreementsAsked', false);

        $row = DB::table('hook_outbox')->where('name', HookName::EventChanged->value)->where('id', '>', $before)->orderBy('id')->first();
        $this->assertNotNull($row);
        $this->assertSame(['agreementsAsked'], array_values((array) json_decode((string) $row->changed_fields, true)));
    }

    /**
     * A caller's headers with a new idempotency key.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, string>
     */
    private function keyed(array $as): array
    {
        return [...$as, 'Idempotency-Key' => 'asked-'.$this->unknownId()->value];
    }
}
