<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Memberships\Standing;

/**
 * The names an import source gives its records' fields under (docs/design.md MIG-2): the import's own
 * words for what it brings, so the import knows no product. A source maps its system's fields onto
 * these, by a map of its own; a field it does not give is left as it is here.
 *
 * A record of people ({@see ImportedRecord} of the kind `people`): its name, required, and where the
 * source has them its email address, its phone number, its day of birth (`Y-m-d`), the source's id for
 * the group of people paid for together that it is in, which is a household here, whether it is the one
 * who pays for that group, the first day it was in that group (`Y-m-d`), and the id of its account at a
 * chat transport. A record that gives the group's field empty puts the person in no household; one that
 * does not carry the field says nothing of a household, and the person stays where they are. A record of
 * memberships: the source's
 * id for the person who holds it and for its plan, both required, the first day of its paid span and its
 * last paid day (`Y-m-d`), and the standing the source gives it, as a {@see Standing}
 * value, for the comparison alone.
 */
final readonly class ImportFields
{
    public const string NAME = 'name';

    public const string EMAIL = 'email';

    public const string PHONE = 'phone';

    public const string DATE_OF_BIRTH = 'dateOfBirth';

    public const string HOUSEHOLD_REFERENCE = 'householdRef';

    public const string HOUSEHOLD_PAYER = 'householdPayer';

    public const string HOUSEHOLD_SINCE = 'householdSince';

    public const string CHAT_ACCOUNT = 'chatAccount';

    public const string PERSON_REFERENCE = 'personRef';

    public const string PLAN_REFERENCE = 'planRef';

    public const string STARTS_ON = 'startsOn';

    public const string PAID_THROUGH = 'paidThrough';

    public const string STANDING = 'standing';

    /** Every name a record of people may carry. */
    public const array PEOPLE = [self::NAME, self::EMAIL, self::PHONE, self::DATE_OF_BIRTH, self::HOUSEHOLD_REFERENCE, self::HOUSEHOLD_PAYER, self::HOUSEHOLD_SINCE, self::CHAT_ACCOUNT];

    /** Every name a record of memberships may carry. */
    public const array MEMBERSHIPS = [self::PERSON_REFERENCE, self::PLAN_REFERENCE, self::STARTS_ON, self::PAID_THROUGH, self::STANDING];

    /**
     * A field as text with something in it, or null: a number is taken as its digits.
     *
     * @param  array<string, string|int|float|bool|null>  $fields  The record's fields.
     * @param  string  $name  The field.
     */
    public static function text(array $fields, string $name): ?string
    {
        $value = $fields[$name] ?? null;
        if (is_int($value)) {
            return (string) $value;
        }
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    /**
     * A field as a day, `Y-m-d`.
     *
     * @param  array<string, string|int|float|bool|null>  $fields  The record's fields.
     * @param  string  $name  The field.
     * @return string|false|null The day; null when it is not given; false when it is given and is not a day.
     */
    public static function day(array $fields, string $name): string|false|null
    {
        $value = self::text($fields, $name);
        if ($value === null) {
            return null;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));

        return $day !== false && $day->format('Y-m-d') === $value ? $value : false;
    }
}
