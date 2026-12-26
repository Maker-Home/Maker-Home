<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Programs\ProgramFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\People\AnyProfileFieldValue;
use App\Support\People\EmergencyContact;
use App\Support\People\ProfileFieldValueToSet;

/**
 * The input of setting a student's fields through their program (EVT-1, MEM-13): the program,
 * and at least one of the date of birth, the emergency contact and values of the organization's fields,
 * each with the rules of its own set. Only what is sent is set.
 */
#[Example(['program' => 'Jx4pS9mC', 'dateOfBirth' => '2012-06-14', 'profileFields' => [['fieldKey' => 'tShirtSize', 'value' => 'L']]])]
#[MinimumFields(2)]
#[NamedInput('emergencyContact', 'emergencyContactInput')]
#[Describes('The program, and only the fields it lists are set. The program is sent with at least one field.')]
#[Describes('The program whose list of the fields its instructors may set names each field sent: one through which the person is the caller\'s student, or any the caller may read, for a field they set by its own set for every person. Each field sent is one the person\'s read with this program answers in programFields.settable; any other, a person who is not the caller\'s student through it, or a program that is not one they hold members.programField.edit within, is refused with permissionMissing.', field: 'program')]
#[Describes('The day the person was born: a day no later than today; null removes it. Refused with inChargeElsewhere while the import source is in charge of the person\'s details.', field: 'dateOfBirth', checkedBeyondRules: true)]
#[Describes('Who to call in an emergency; null removes it.', field: 'emergencyContact')]
#[Describes('Values of the organization\'s fields, each field named once and each one the program lists. A field named twice, or one not in use, is refused with invalidArgument naming it, and nothing is set.', field: 'profileFields')]
#[Describes('The key of a field in use.', field: 'profileFields.*.fieldKey')]
#[Describes('The value in its field\'s type\'s form, as setPersonProfileFields takes it; null clears it. A value that does not fit the field\'s type is refused as invalidArgument naming it, and nothing is set.', field: 'profileFields.*.value')]
#[Describes('The contact\'s name.', field: 'emergencyContact.name')]
#[Describes('Their phone number.', field: 'emergencyContact.phone')]
#[Describes('What this contact is to the person, in their own words.', field: 'emergencyContact.relationship')]
final class ChangePersonProgramFieldsRequest extends ApiRequest
{
    use PersonFields;
    use ReadsDateOfBirth;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        $details = $this->detailRules();

        return [
            'program' => ['required', 'string', ProgramFields::ID_PATTERN],
            'dateOfBirth' => $this->dateOfBirthRules('sometimes'),
            'emergencyContact' => $details['emergencyContact'],
            'emergencyContact.name' => $details['emergencyContact.name'],
            'emergencyContact.phone' => $details['emergencyContact.phone'],
            'emergencyContact.relationship' => $details['emergencyContact.relationship'],
            'profileFields' => ['sometimes', 'list', 'min:1', 'max:'.ProfileFieldRules::MOST_VALUES],
            'profileFields.*' => ['array'],
            'profileFields.*.fieldKey' => ['required', 'string', ProfileFieldRules::KEY_PATTERN],
            'profileFields.*.value' => ['present', new AnyProfileFieldValue],
        ];
    }

    /**
     * The program's public id.
     */
    public function program(): string
    {
        return (string) $this->validated('program');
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
        return ProfileFieldRules::valuesToSet($this, 'profileFields');
    }

    /**
     * The values of the organization's fields are held to their types where they are set, so a blank
     * string in one reaches that check as sent.
     *
     * @return list<string>
     */
    #[\Override]
    protected function ownValues(): array
    {
        return ['profileFields'];
    }

    /**
     * Whether an input key is one the rules declare; the items of a list sent as a value are the value's own.
     *
     * @param  string  $inputKey  The key, in dot form.
     * @param  array<array-key, string>  $allowedKeys  The rules' keys.
     */
    #[\Override]
    protected function isKnownField(string $inputKey, array $allowedKeys): bool
    {
        return ProfileFieldRules::isInsideValue($inputKey, 'profileFields') || parent::isKnownField($inputKey, $allowedKeys);
    }
}
