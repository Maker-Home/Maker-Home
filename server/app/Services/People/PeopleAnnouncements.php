<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;

/**
 * The people part's hooks (docs/design.md section 6.3, INT-7, INT-8, R89): the one place the four hooks
 * about a person are announced, so each one's payload has one shape, written here.
 *
 * Every payload is ids and the names of the fields that changed, as the API names them, and nothing
 * else: no name, address, date or any other value of a person, so a subscription marked as carrying
 * personal data receives exactly what an unmarked one does, and a subscriber reads the record again for
 * the values. The payloads:
 *
 * - `person.created`: `personId`; changed, the fields the record starts with (`displayName`, `legalName`, and each of
 *   `dateOfBirth`, `email`, `phone`, `postalAddress` and `emergencyContact` that was given).
 * - `person.updated`: `personId`; changed, the fields that changed. A change that changes nothing is
 *   not announced.
 * - `person.merged`: `personId` (the record kept), `mergedPersonId`, and `signInAddressChangeId` where
 *   the merge released a sign-in address; changed, the kept record's own fields that the merge filled
 *   from the merged one (`dateOfBirth`, `statedAge`, `postalAddress`, `emergencyContact`), and `contactPoints` where
 *   the merged record's points moved to it.
 * - `signInAddress.changed`: `personId`, `contactPointId`, `signInAddressChangeId`, and `idCheckId`
 *   where an ID check allowed it; changed, `signInAddress`, and `email` where the new address is now
 *   also the one messages go to.
 */
final readonly class PeopleAnnouncements
{
    /** @var array<string, string> The person's columns, each with the API field it is part of. */
    public const array FIELDS_OF_COLUMNS = [
        'display_name' => 'displayName',
        'legal_name' => 'legalName',
        'date_of_birth' => 'dateOfBirth',
        'stated_age' => 'statedAge',
        'postal_line_1' => 'postalAddress',
        'postal_line_2' => 'postalAddress',
        'postal_line_3' => 'postalAddress',
        'postal_city' => 'postalAddress',
        'postal_region' => 'postalAddress',
        'postal_code' => 'postalAddress',
        'postal_country' => 'postalAddress',
        'emergency_contact_name' => 'emergencyContact',
        'emergency_contact_phone' => 'emergencyContact',
        'emergency_contact_relationship' => 'emergencyContact',
    ];

    /**
     * @param  HookAnnouncer  $hooks  The one announcer.
     */
    public function __construct(private HookAnnouncer $hooks) {}

    /**
     * Announce a person made.
     *
     * @param  Person  $person  The person, saved.
     * @param  list<string>  $fields  The API's names of the fields the record starts with.
     */
    public function created(Person $person, array $fields): void
    {
        $this->hooks->announce(HookName::PersonCreated, ['personId' => $person->publicId()->value], $fields);
    }

    /**
     * Announce a change of a person's fields; nothing when none changed.
     *
     * @param  Person  $person  The person.
     * @param  list<string>  $changedFields  The API's names of the fields that changed.
     */
    public function updated(Person $person, array $changedFields): void
    {
        if ($changedFields === []) {
            return;
        }
        $this->hooks->announce(HookName::PersonUpdated, ['personId' => $person->publicId()->value], $changedFields);
    }

    /**
     * Announce a merge.
     *
     * @param  Person  $kept  The record kept.
     * @param  Person  $merged  The record merged into it.
     * @param  list<string>  $changedFields  The API's names of the kept record's fields the merge filled.
     * @param  ?SignInAddressChange  $released  The change that released a sign-in address, where there was one.
     */
    public function merged(Person $kept, Person $merged, array $changedFields, ?SignInAddressChange $released): void
    {
        $this->hooks->announce(HookName::PersonMerged, [
            'personId' => $kept->publicId()->value,
            'mergedPersonId' => $merged->publicId()->value,
            'signInAddressChangeId' => $released?->publicId()->value,
        ], $changedFields);
    }

    /**
     * Announce a changed sign-in address.
     *
     * @param  Person  $person  The person.
     * @param  ContactPoint  $point  The point that is now the sign-in address.
     * @param  SignInAddressChange  $change  The change, as recorded.
     * @param  ?SignInAddressCheck  $check  The ID check that allowed it, where one did.
     * @param  bool  $nowForMessages  Whether the new address became the one messages go to in this change.
     */
    public function signInAddressChanged(Person $person, ContactPoint $point, SignInAddressChange $change, ?SignInAddressCheck $check, bool $nowForMessages): void
    {
        $this->hooks->announce(HookName::SignInAddressChanged, [
            'personId' => $person->publicId()->value,
            'contactPointId' => $point->publicId()->value,
            'signInAddressChangeId' => $change->publicId()->value,
            'idCheckId' => $check?->publicId()->value,
        ], $nowForMessages ? ['signInAddress', 'email'] : ['signInAddress']);
    }

    /**
     * The API's names of the person's fields whose columns differ between two readings of the row, in
     * the order the columns are listed.
     *
     * @param  array<string, mixed>  $before  The columns as they were.
     * @param  array<string, mixed>  $after  The columns as they are.
     * @return list<string>
     */
    public static function changedFields(array $before, array $after): array
    {
        $fields = [];
        foreach (self::FIELDS_OF_COLUMNS as $column => $field) {
            if (($before[$column] ?? null) !== ($after[$column] ?? null) && ! in_array($field, $fields, true)) {
                $fields[] = $field;
            }
        }

        return $fields;
    }
}
