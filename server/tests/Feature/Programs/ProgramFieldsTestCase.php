<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\People\ProfileFieldType;
use App\Enums\People\ProfileFieldVisibility;
use App\Enums\Programs\InstructorEditableField;
use App\Enums\Programs\RosterScope;
use App\Models\People\Person;
use App\Models\People\ProfileField;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\People\ProfileFields;
use App\Services\Programs\ProgramEditableFields;
use App\Support\People\NewProfileField;
use App\Support\Permissions\GrantLimit;
use App\Support\Programs\EditableFieldItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\Files\LocalStorageInTest;

/**
 * The base of the tests of a program's fields (docs/design.md EVT-1, MEM-13, PRM-5): a program that lists
 * some fields of a person its instructors may set, a guide on its list of instructors who teaches a class
 * of it and whose instructor certification carries members.programField.set within the program, and a
 * student registered for that class. The clock stands still, and every person is the test's own.
 */
abstract class ProgramFieldsTestCase extends StudentsTestCase
{
    use LocalStorageInTest;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
    }

    /**
     * A program that lists some fields, the guide and a student of the guide's class of it.
     *
     * @param  list<EditableFieldItem>  $items  The fields the program lists.
     * @param  list<Permission>  $permissions  What the program's instructor certification carries within it.
     * @return array{0: Program, 1: Session, 2: Person, 3: Person} The program, the class, the guide and the student.
     */
    protected function guided(array $items, array $permissions = [Permission::MembersProgramFieldEdit]): array
    {
        [$session, $program] = $this->scopedClass(RosterScope::Registered);
        $guide = $this->member(null);
        $this->teach($session, [$guide]);
        $this->carries($program, $permissions);
        $this->lists($program, $items);
        $student = $this->member(null);
        $this->registered($session, $student);

        return [$program, $session, $guide, $student];
    }

    /**
     * Give a person a role that carries members.programField.edit, limited to a program.
     *
     * @param  Person  $person  The person.
     * @param  Program  $program  The program.
     */
    protected function limitedRole(Person $person, Program $program): void
    {
        $this->grantPermissions($person, [Permission::MembersProgramFieldEdit], new GrantLimit(HoldingLimitType::Program, $program->public_id));
    }

    /**
     * Set a program's list, as the programs part writes it.
     *
     * @param  Program  $program  The program.
     * @param  list<EditableFieldItem>  $items  The fields, in order.
     */
    protected function lists(Program $program, array $items): void
    {
        $checked = [];
        foreach ($items as $item) {
            $key = $item->profileFieldKey === null ? null : $this->stored(ProfileField::class)->where('key', $item->profileFieldKey)->sole()->id;
            $checked[] = [$item, $key];
        }
        DB::transaction(fn (): null => $this->app->make(ProgramEditableFields::class)->set($this->stored(Program::class)->whereKey($program->id)->sole(), $checked));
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
     * Set a student's fields through a program.
     *
     * @param  Person  $person  The person.
     * @param  Program|string  $program  The program, or the id sent.
     * @param  array<string, mixed>  $fields  The fields sent beside it.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function setFields(Person $person, Program|string $program, array $fields, array $as): TestResponse
    {
        return $this->callOperationFromRead('PATCH', '/api/v1/people/'.$person->public_id.'/programFields', ['program' => $program instanceof Program ? $program->public_id : $program, ...$fields], $this->withTagOf('/api/v1/people/'.$person->public_id, $as));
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
     * The program each change entry of a record written by an operation names as the one it was reached
     * through, in the entries' order; null for an entry that names none.
     *
     * @param  string  $recordPublicId  The record's public id.
     * @param  string  $operationId  The operation.
     * @return list<?string>
     */
    protected function throughPrograms(string $recordPublicId, string $operationId): array
    {
        $named = [];
        foreach (DB::table('audit_entries')->where('record_public_id', $recordPublicId)->where('operation_id', $operationId)->where('type', 'change')->orderBy('sequence')->pluck('changes')->all() as $changes) {
            $found = null;
            foreach ((array) json_decode((string) $changes, true) as $change) {
                if (is_array($change) && ($change['field'] ?? null) === 'throughPrograms') {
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
