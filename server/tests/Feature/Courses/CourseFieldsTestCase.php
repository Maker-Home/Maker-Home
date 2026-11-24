<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Courses\InstructorEditableField;
use App\Enums\Courses\RosterScope;
use App\Enums\People\ProfileFieldType;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\People\ProfileField;
use App\Models\Permissions\RoleGrant;
use App\Services\Courses\CourseEditableFields;
use App\Services\People\ProfileFields;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Courses\EditableFieldItem;
use App\Support\People\NewProfileField;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\Files\LocalStorageInTest;

/**
 * The base of the tests of a course's fields (docs/design.md EVT-1, MEM-13, PRM-5): a course that lists
 * some fields of a person its instructors may set, a guide on its list of instructors who teaches a class
 * of it and whose instructor certification carries members.courseField.set within the course, and a
 * student registered for that class. The clock stands still, and every person is the test's own.
 */
abstract class CourseFieldsTestCase extends StudentsTestCase
{
    use LocalStorageInTest;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
    }

    /**
     * A course that lists some fields, the guide and a student of the guide's class of it.
     *
     * @param  list<EditableFieldItem>  $items  The fields the course lists.
     * @param  list<Permission>  $apart  What the course's instructor certification carries within it.
     * @return array{0: Course, 1: Event, 2: Person, 3: Person} The course, the class, the guide and the student.
     */
    protected function guided(array $items, array $apart = [Permission::MembersCourseFieldEdit]): array
    {
        [$event, $course] = $this->scopedClass(RosterScope::Registered);
        $guide = $this->member(null);
        $this->teach($event, [$guide]);
        $this->carries($course, [], $apart);
        $this->lists($course, $items);
        $student = $this->member(null);
        $this->registered($event, $student);

        return [$course, $event, $guide, $student];
    }

    /**
     * Give a person a role that carries members.courseField.set, limited to a course.
     *
     * @param  Person  $person  The person.
     * @param  Course  $course  The course.
     */
    protected function limitedRole(Person $person, Course $course): void
    {
        $levels = [];
        foreach (PermissionArea::cases() as $area) {
            $levels[$area->value] = Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Course fields '.$this->ids->next()->value, new AreaLevels($levels), [Permission::MembersCourseFieldEdit]));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Course, $course->public_id)));
    }

    /**
     * Set a course's list, as the courses part writes it.
     *
     * @param  Course  $course  The course.
     * @param  list<EditableFieldItem>  $items  The fields, in order.
     */
    protected function lists(Course $course, array $items): void
    {
        $checked = [];
        foreach ($items as $item) {
            $key = $item->profileFieldKey === null ? null : $this->stored(ProfileField::class)->where('key', $item->profileFieldKey)->sole()->id;
            $checked[] = [$item, $key];
        }
        DB::transaction(fn (): null => $this->app->make(CourseEditableFields::class)->set($this->stored(Course::class)->whereKey($course->id)->sole(), $checked));
    }

    /**
     * One of the organization's fields, made under a key of its own.
     *
     * @param  ProfileFieldVisibility  $visibility  Who sees its values.
     * @param  ProfileFieldType  $type  Its type.
     */
    protected function profileField(ProfileFieldVisibility $visibility = ProfileFieldVisibility::Profile, ProfileFieldType $type = ProfileFieldType::Text): ProfileField
    {
        $made = $this->app->make(ProfileFields::class)->create(new NewProfileField('field'.bin2hex(random_bytes(5)), 'A sample field', $visibility, false, $type));
        $this->assertInstanceOf(ProfileField::class, $made);

        return $made;
    }

    /**
     * An item for a built-in field.
     *
     * @param  InstructorEditableField  $field  The field.
     */
    protected static function item(InstructorEditableField $field): EditableFieldItem
    {
        return new EditableFieldItem($field);
    }

    /**
     * Set a student's fields through a course.
     *
     * @param  Person  $person  The person.
     * @param  Course|string  $course  The course, or the id sent.
     * @param  array<string, mixed>  $fields  The fields sent beside it.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function setFields(Person $person, Course|string $course, array $fields, array $as): TestResponse
    {
        return $this->callOperationFromRead('PATCH', '/api/v1/people/'.$person->public_id.'/courseFields', ['course' => $course instanceof Course ? $course->public_id : $course, ...$fields], $this->withTagOf('/api/v1/people/'.$person->public_id, $as));
    }

    /**
     * Set a person's private photo.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function setPhoto(Person $person, array $as): TestResponse
    {
        return $this->callOperationWithBody('PUT', '/api/v1/people/'.$person->public_id.'/privatePhoto', self::png(), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $as));
    }

    /**
     * Call an operation with a body of bytes, as the base does, acting again as the tests' person after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path.
     * @param  string  $body  The body.
     * @param  string  $contentType  What it is said to be.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperationWithBody(string $method, string $uri, string $body, string $contentType, array $headers = []): TestResponse
    {
        Once::flush();
        $response = parent::callOperationWithBody($method, $uri, $body, $contentType, $headers);
        $this->actors->actAs(FakeActorContext::person());

        return $response;
    }

    /**
     * The course each change entry of a record written by an operation names as the one it was reached
     * through, in the entries' order; null for an entry that names none.
     *
     * @param  string  $recordPublicId  The record's public id.
     * @param  string  $operationId  The operation.
     * @return list<?string>
     */
    protected function throughCourses(string $recordPublicId, string $operationId): array
    {
        $named = [];
        foreach (DB::table('audit_entries')->where('record_public_id', $recordPublicId)->where('operation_id', $operationId)->where('type', 'change')->orderBy('sequence')->pluck('changes')->all() as $changes) {
            $found = null;
            foreach ((array) json_decode((string) $changes, true) as $change) {
                if (is_array($change) && ($change['field'] ?? null) === 'throughCourses') {
                    $found = (string) $change['after'];
                }
            }
            $named[] = $found;
        }

        return $named;
    }

    /**
     * The fields of the change entries of a record written by an operation, each with its value before and
     * after where the entry keeps them, in the entries' order.
     *
     * @param  string  $recordPublicId  The record's public id.
     * @param  string  $operationId  The operation.
     * @return list<array<string, array{0: mixed, 1: mixed}>>
     */
    protected function changesOf(string $recordPublicId, string $operationId): array
    {
        $entries = [];
        foreach (DB::table('audit_entries')->where('record_public_id', $recordPublicId)->where('operation_id', $operationId)->where('type', 'change')->orderBy('sequence')->pluck('changes')->all() as $changes) {
            $fields = [];
            foreach ((array) json_decode((string) $changes, true) as $change) {
                if (is_array($change)) {
                    $fields[(string) $change['field']] = [$change['before'] ?? null, $change['after'] ?? null];
                }
            }
            $entries[] = $fields;
        }

        return $entries;
    }

    /**
     * A small PNG picture.
     */
    protected static function png(): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', 2, 2, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", 2), 2))).$chunk('IEND', '');
    }
}
