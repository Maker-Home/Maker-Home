<?php

declare(strict_types=1);

namespace Providers\WildApricot;

use App\Support\Imports\ImportFields;

/**
 * Which of the account's contact fields give each of the import's fields ({@see ImportFields}): data the
 * provider reads from its `fieldMap` setting, never code, since what each field of an account holds is
 * known only once the account has been looked at. No map is shipped, and none is guessed.
 *
 *     {
 *       "people": {
 *         "name": ["FirstName", "LastName"],
 *         "email": "Email",
 *         "dateOfBirth": "Birth date",
 *         "householdRef": "Bundle Id",
 *         "householdPayer": {"from": "Member role", "equals": "<the role's label>"},
 *         "chatAccount": "<the field that holds the chat account's id>"
 *       },
 *       "memberships": {
 *         "planRef": "MembershipLevel.Id",
 *         "startsOn": "Member since",
 *         "paidThrough": "Renewal due",
 *         "standing": {"from": "Status", "values": {"<the account's status>": "good"}}
 *       }
 *     }
 *
 * Each entry names where a field comes from: a property of the contact as the API gives it, a dotted path
 * into one (`MembershipLevel.Id`), or else one of its field values, by field name or by system code. A
 * list of them is joined with spaces; `equals` makes a yes or no of whether the value is that text;
 * `values` turns the account's values into the import's, and a value it does not name into none. A day
 * is taken as its date alone. `people` must say where the name comes from, and `memberships`, where it
 * is given, where the plan does; a contact with no value there holds no membership. `householdRef` is
 * the bundle a contact is in, which is a household here, and `householdPayer` whether the contact is its
 * coordinator, who pays for it (D194); a contact in no bundle is in no household.
 *
 * A field a contact does not carry at all is left out of its record, so the import reads it as not
 * given and never as empty: a last paid day that is not given writes no span. A name that is neither one
 * of the contact's documented properties ({@see PROPERTIES}) nor one of the account's fields is a mistake
 * in the map, which {@see unknownNames()} finds, and the source then reads nothing.
 */
final readonly class FieldMap
{
    /** The import's fields that are days, taken as `Y-m-d`. */
    private const array DAYS = [ImportFields::DATE_OF_BIRTH, ImportFields::HOUSEHOLD_SINCE, ImportFields::STARTS_ON, ImportFields::PAID_THROUGH];

    /** The properties the vendor documents on a contact, beside its field values; some only on a member. */
    public const array PROPERTIES = ['Id', 'Url', 'FirstName', 'LastName', 'Organization', 'Email', 'DisplayName', 'ProfileLastUpdated', 'MembershipLevel', 'MembershipEnabled', 'Status', 'IsAccountAdministrator', 'TermsOfUseAccepted', 'FieldValues'];

    /**
     * @param  array<string, FieldSource>  $people  Where each field of a person comes from.
     * @param  array<string, FieldSource>  $memberships  Where each field of a membership comes from; empty when the map reads none.
     */
    public function __construct(
        public array $people,
        public array $memberships,
    ) {}

    /**
     * Read the map from the setting's text.
     *
     * @param  ?string  $json  The setting; null when it is not set.
     * @return self|string The map, or why there is none, for an admin.
     */
    public static function read(?string $json): self|string
    {
        if ($json === null || trim($json) === '') {
            return 'The field map, which says which of the account\'s fields give each of the import\'s, is not set, so nothing is read. It is set once the account\'s fields have been surveyed.';
        }
        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return 'The field map is not JSON.';
        }
        if (! is_array($data) || array_diff(array_keys($data), ['people', 'memberships']) !== []) {
            return 'The field map is an object of people and, where memberships are read, memberships.';
        }
        $people = self::section($data['people'] ?? null, ImportFields::PEOPLE, 'people');
        $memberships = array_key_exists('memberships', $data)
            ? self::section($data['memberships'], array_values(array_diff(ImportFields::MEMBERSHIPS, [ImportFields::PERSON_REFERENCE])), 'memberships')
            : [];
        if (is_string($people)) {
            return $people;
        }
        if (is_string($memberships)) {
            return $memberships;
        }
        if (! isset($people[ImportFields::NAME])) {
            return 'The field map does not say where a person\'s name comes from.';
        }
        if ($memberships !== [] && ! isset($memberships[ImportFields::PLAN_REFERENCE])) {
            return 'The field map does not say where a membership\'s plan comes from.';
        }

        return new self($people, $memberships);
    }

    /**
     * A contact's fields as a person, by the import's names.
     *
     * @param  array<array-key, mixed>  $contact  The contact as the API gives it.
     * @return array<string, string|bool|null>
     */
    public function person(array $contact): array
    {
        return self::fieldsOf($this->people, $contact);
    }

    /**
     * A contact's fields as a membership, by the import's names; null when the map reads no memberships
     * or the contact holds none.
     *
     * @param  array<array-key, mixed>  $contact  The contact as the API gives it.
     * @return ?array<string, string|bool|null>
     */
    public function membership(array $contact): ?array
    {
        if ($this->memberships === []) {
            return null;
        }
        $fields = self::fieldsOf($this->memberships, $contact);

        return is_string($fields[ImportFields::PLAN_REFERENCE] ?? null) ? $fields : null;
    }

    /**
     * The names the map reads that are neither a documented property of a contact, by the first step of a
     * dotted path, nor among the account's fields, in the order the map gives them.
     *
     * @param  list<string>  $fieldNames  The names and system codes of the account's fields.
     * @return list<string>
     */
    public function unknownNames(array $fieldNames): array
    {
        $unknown = [];
        foreach ([...$this->people, ...$this->memberships] as $source) {
            foreach ($source->paths as $path) {
                $first = explode('.', $path)[0];
                if (! in_array($first, self::PROPERTIES, true) && ! in_array($path, $fieldNames, true)) {
                    $unknown[] = $path;
                }
            }
        }

        return array_values(array_unique($unknown));
    }

    /**
     * One section of the map.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The section as decoded: an object of entries.
     * @param  list<string>  $names  The import's fields it may give.
     * @param  string  $section  Its name, for the message.
     * @return array<string, FieldSource>|string The entries, or what is wrong.
     */
    private static function section(mixed $value, array $names, string $section): array|string
    {
        if (! is_array($value) || array_is_list($value) && $value !== []) {
            return "The field map's {$section} is not an object of the import's fields.";
        }
        $sources = [];
        foreach ($value as $name => $entry) {
            $name = (string) $name;
            if (! in_array($name, $names, true)) {
                return "The field map's {$section} names {$name}, which the import does not take.";
            }
            $source = FieldSource::read($entry);
            if ($source === null) {
                return "The field map's {$section} says where {$name} comes from in a way it cannot read.";
            }
            $sources[$name] = $source;
        }

        return $sources;
    }

    /**
     * A contact's fields by the entries of one section, leaving out each field it does not carry.
     *
     * @param  array<string, FieldSource>  $sources  The entries.
     * @param  array<array-key, mixed>  $contact  The contact.
     * @return array<string, string|bool|null>
     */
    private static function fieldsOf(array $sources, array $contact): array
    {
        $fields = [];
        foreach ($sources as $name => $source) {
            if (! $source->carriedBy($contact)) {
                continue;
            }
            $value = $source->valueIn($contact);
            if (is_string($value) && in_array($name, self::DAYS, true)) {
                $value = preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? substr($value, 0, 10) : $value;
            }
            $fields[$name] = $value;
        }

        return $fields;
    }
}
