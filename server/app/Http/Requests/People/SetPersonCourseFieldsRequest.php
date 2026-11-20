<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Courses\CourseFields;
use App\Http\Requests\Directory\ProfileFieldRules;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\People\EmergencyContact;
use App\Support\People\ProfileFieldValueToSet;

/**
 * The input of setting a student's fields through their course (docs/design.md EVT-1, MEM-13): the course,
 * and at least one of the date of birth, the emergency contact and values of the organization's fields,
 * each with the rules of its own set. Only what is sent is set.
 */
#[MinimumFields(2)]
#[NamedInput('emergencyContact', 'emergencyContactInput')]
#[Describes('The course, and only the fields it lists are set. The course is sent with at least one field.')]
#[Describes('The course whose list of the fields its instructors may set names each field sent: one through which the person is the caller\'s student, or any the caller may read, for a field they set by its own set for every person. Each field sent is one the person\'s read with this course answers in courseFields.settable; any other, a person who is not the caller\'s student through it, or a course that is not one they hold members.courseField.set within, is refused with permissionMissing.', field: 'course')]
#[Describes('The day the person was born: a day no later than today; null removes it. Refused with inChargeElsewhere while the import source is in charge of the person\'s details.', field: 'dateOfBirth', checkedBeyondRules: true)]
#[Describes('Who to call in an emergency; null removes it.', field: 'emergencyContact')]
#[Describes('Values of the organization\'s fields, each field named once and each one the course lists. A field named twice, or one not in use, is refused with malformed naming it, and nothing is set.', field: 'profileFields')]
#[Describes('The key of a field in use.', field: 'profileFields.*.fieldKey')]
#[Describes('The value as text; null clears it.', field: 'profileFields.*.value')]
final class SetPersonCourseFieldsRequest extends ApiRequest
{
    use PersonFields;
    use ReadsDateOfBirth;

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        $details = $this->detailRules();

        return [
            'course' => ['required', 'string', CourseFields::ID_PATTERN],
            'dateOfBirth' => $this->dateOfBirthRules('sometimes'),
            'emergencyContact' => $details['emergencyContact'],
            'emergencyContact.name' => $details['emergencyContact.name'],
            'emergencyContact.phone' => $details['emergencyContact.phone'],
            'emergencyContact.relationship' => $details['emergencyContact.relationship'],
            'profileFields' => ['sometimes', 'list', 'min:1', 'max:'.ProfileFieldRules::MOST_VALUES],
            'profileFields.*' => ['array'],
            'profileFields.*.fieldKey' => ['required', 'string', ProfileFieldRules::KEY_PATTERN],
            'profileFields.*.value' => ['present', 'nullable', 'string', 'min:1', ProfileFieldRules::VALUE_MAX],
        ];
    }

    /**
     * The course's public id.
     */
    public function course(): string
    {
        return (string) $this->validated('course');
    }

    /**
     * Whether the date of birth is sent, null included.
     */
    public function setsDateOfBirth(): bool
    {
        return $this->sent('dateOfBirth');
    }

    /**
     * The day of birth sent; null removes it.
     */
    public function dateOfBirth(): ?\DateTimeImmutable
    {
        return $this->sentDateOfBirth();
    }

    /**
     * Whether the emergency contact is sent, null included.
     */
    public function setsEmergencyContact(): bool
    {
        return $this->sent('emergencyContact');
    }

    /**
     * The emergency contact sent; null removes it.
     */
    public function emergencyContact(): ?EmergencyContact
    {
        return $this->sentEmergencyContact();
    }

    /**
     * The values of the organization's fields, in the order sent; none where none were sent.
     *
     * @return list<ProfileFieldValueToSet>
     */
    public function profileFieldValues(): array
    {
        $sent = $this->validated('profileFields');
        $values = [];
        foreach (is_array($sent) ? $sent : [] as $value) {
            if (is_array($value)) {
                $text = $value['value'] ?? null;
                $values[] = new ProfileFieldValueToSet((string) ($value['fieldKey'] ?? ''), is_string($text) ? $text : null);
            }
        }

        return $values;
    }
}
