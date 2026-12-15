<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Programs\InstructorEditableField;
use App\Models\People\Person;
use Tests\Feature\Programs\ProgramFieldsTestCase;

/**
 * An instructor sets a student's program fields from the student's tag (docs/design.md API-26, EVT-1): from one
 * another's change moved past the write is refused `changedSinceRead` and sets nothing, and from the tag the
 * student's read gives them it is taken, answering the student with the tag their read now gives.
 */
final class ProgramFieldsTagTest extends ProgramFieldsTestCase
{
    public function test_a_students_fields_are_set_from_their_tag_and_refused_from_a_stale_one(): void
    {
        [$program, , $guide, $student] = $this->guided([self::item(InstructorEditableField::DateOfBirth)]);
        $as = $this->live($guide);
        $read = '/api/v1/people/'.$student->public_id;
        $stale = $this->withTagOf($read, $as);
        $this->setFields($student, $program, ['dateOfBirth' => '1990-04-05'], $as)->assertStatus(200);

        $this->callOperation('PATCH', $read.'/programFields', ['program' => $program->public_id, 'dateOfBirth' => '1991-06-07'], $stale)
            ->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertSame('1990-04-05', $this->stored(Person::class)->whereKey($student->id)->sole()->date_of_birth);

        $taken = $this->callOperation('PATCH', $read.'/programFields', ['program' => $program->public_id, 'dateOfBirth' => '1991-06-07'], $this->withTagOf($read, $as))->assertStatus(200);
        $this->assertSame($this->callOperation('GET', $read, headers: $as)->json('etag'), $taken->json('etag'));
    }
}
