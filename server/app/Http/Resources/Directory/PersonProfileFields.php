<?php

declare(strict_types=1);

namespace App\Http\Resources\Directory;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\People\Person;
use App\Models\People\ProfileField as ProfileFieldRecord;
use App\Models\People\ProfileFieldValue as ProfileFieldValueRecord;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * A person's values of the fields the organization defines (docs/design.md MEM-13, SEC-10), in three
 * lists by who sees them: the values seen wherever the name is, those seen as contact details are, and
 * those only admins who record for their own work see. A caller is given only the lists whose class they
 * see of the person, so a person under 18 on a household's account reads only the first of another's
 * (D187). Each list holds the values set, of fields in use, in the fields' key order.
 */
final readonly class PersonProfileFields implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $personId  The person.
     * @param  list<ProfileFieldValue>  $nameFields  The values seen wherever the person's name is.
     * @param  list<ProfileFieldValue>  $profileFields  The values seen as the person's contact details are.
     * @param  list<ProfileFieldValue>  $adminFields  The values only admins who record for their own work see.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $personId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public array $nameFields,
        #[Visibility(VisibilityClass::Profile)] public array $profileFields,
        #[Visibility(VisibilityClass::Admin)] public array $adminFields,
    ) {}

    /**
     * The answer for a person's values.
     *
     * @param  Person  $person  The person.
     * @param  list<array{0: ProfileFieldRecord, 1: ProfileFieldValueRecord}>  $values  Their values, each with its field, in the fields' key order.
     */
    public static function of(Person $person, array $values): self
    {
        $lists = ['name' => [], 'profile' => [], 'admin' => []];
        foreach ($values as [$field, $value]) {
            $lists[$field->visibility->value][] = new ProfileFieldValue($field->key, $field->name, $value->value, $value->shown_in_directory);
        }

        return new self($person->publicId(), $lists[ProfileFieldVisibility::Name->value], $lists[ProfileFieldVisibility::Profile->value], $lists[ProfileFieldVisibility::Admin->value]);
    }

    /**
     * The person whose values these are.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }
}
