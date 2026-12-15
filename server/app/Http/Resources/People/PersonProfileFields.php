<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\People\Person;
use App\Models\People\ProfileField as ProfileFieldRecord;
use App\Models\People\ProfileFieldValue as ProfileFieldValueRecord;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * A person's values of the fields the organization defines (docs/design.md MEM-13, SEC-10), in two
 * lists by who sees them: those seen as contact details are, and those only admins who record for their
 * own work see. A caller is given only the lists whose session they see of the person, beside the person's
 * id (D187). Each list holds the values set, of fields in use, in the fields' key order.
 */
final readonly class PersonProfileFields implements PersonRecordResource
{
    /**
     * @param  PublicId  $personId  The person.
     * @param  list<ProfileFieldValue>  $profileFields  The values seen as the person's contact details are.
     * @param  list<ProfileFieldValue>  $adminFields  The values only admins who record for their own work see.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $personId,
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
        $lists = [ProfileFieldVisibility::Profile->value => [], ProfileFieldVisibility::Admin->value => []];
        foreach ($values as [$field, $value]) {
            $lists[$field->visibility->value][] = ProfileFieldValue::of($field, $value);
        }

        return new self($person->publicId(), $lists[ProfileFieldVisibility::Profile->value], $lists[ProfileFieldVisibility::Admin->value]);
    }

    /**
     * The person whose values these are.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
