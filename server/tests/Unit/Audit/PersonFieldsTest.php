<?php

declare(strict_types=1);

namespace Tests\Unit\Audit;

use App\Enums\AuditClass;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\People\Person as PersonAnswer;
use App\Models\People\Person;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Audit\PersonFields;
use Illuminate\Support\Str;
use Tests\Support\Audit\AuditedLink;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * Which kept-apart values in the trail are a person's fields (docs/design.md AUD-7, AUD-9, SEC-10): each
 * is declared on its model beside its audit class, names the answer fields its visibility class is read
 * from, and every model that declares any is registered, so none is left shown to nobody by mistake.
 */
final class PersonFieldsTest extends TestCase
{
    public function test_every_declared_person_field_is_a_sensitive_column_whose_class_the_answer_declares_and_its_person_a_reference(): void
    {
        $findings = [];
        foreach (AuditedModelCensus::applicationModels() as $model) {
            $declared = $model::auditPersonFields();
            if ($declared === null) {
                continue;
            }
            $classes = $model::auditClasses();
            foreach ($declared->fields as $column => $answered) {
                if (($classes[$column] ?? null) !== AuditClass::Sensitive) {
                    $findings[] = "{$model}: {$column} is not a sensitive column";
                }
                if ($answered === [] || $declared->classesOf(Str::camel($column)) === []) {
                    $findings[] = "{$model}: {$column} names no answer field";
                }
            }
            if ($declared->personColumn !== null && ! isset($model::auditReferences()[$declared->personColumn])) {
                $findings[] = "{$model}: {$declared->personColumn} is not a reference";
            }
        }

        $this->assertSame([], $findings);
    }

    public function test_every_model_that_declares_person_fields_is_registered(): void
    {
        $records = $this->app->make(PersonFieldRecords::class);
        $unregistered = [];
        foreach (AuditedModelCensus::applicationModels() as $model) {
            if ($model::auditPersonFields() !== null && $records->forKind((new $model)->auditRecordKind()) === null) {
                $unregistered[] = $model;
            }
        }

        $this->assertSame([], $unregistered);
        $this->assertNotNull($records->forKind('person'));
        $this->assertNotNull($records->forKind('contactPoint'));
    }

    public function test_a_persons_fields_are_read_by_the_classes_their_answer_fields_declare(): void
    {
        $records = $this->app->make(PersonFieldRecords::class);
        $person = $records->forKind('person');
        $point = $records->forKind('contactPoint');
        $this->assertNotNull($person);
        $this->assertNotNull($point);

        $this->assertSame([VisibilityClass::Age], $person->classesOf('dateOfBirth'));
        $this->assertSame([VisibilityClass::Name], $person->classesOf('name'));
        $this->assertSame([VisibilityClass::Profile], $person->classesOf('postalLine1'));
        $this->assertSame([VisibilityClass::Profile], $person->classesOf('emergencyContactPhone'));
        $this->assertSame([], $person->classesOf('mergedIntoPersonId'));
        $this->assertNull($person->personField());
        $this->assertSame([VisibilityClass::Profile, VisibilityClass::SignIn], $point->classesOf('value'));
        $this->assertSame('personId', $point->personField());
    }

    public function test_an_answer_field_with_no_visibility_class_is_refused(): void
    {
        $this->expectException(\LogicException::class);
        (new PersonFields(['name' => [new PersonField(PersonAnswer::class, 'nothingHere')]]))->classesOf('name');
    }

    public function test_a_model_that_declares_no_person_fields_cannot_be_registered(): void
    {
        $this->expectException(\LogicException::class);
        (new PersonFieldRecords)->add(AuditedLink::class);
    }

    public function test_a_kind_is_registered_once(): void
    {
        $records = new PersonFieldRecords;
        $records->add(Person::class);

        $this->expectException(\LogicException::class);
        $records->add(Person::class);
    }
}
