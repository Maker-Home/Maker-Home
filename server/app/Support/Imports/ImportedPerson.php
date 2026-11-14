<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;

/**
 * A person as a source gives them (docs/design.md MIG-2), read from a record by {@see ImportFields}.
 */
final readonly class ImportedPerson
{
    /**
     * @param  string  $outsideId  The source's id for them.
     * @param  string  $name  Their name, as one text.
     * @param  ?string  $email  Their email address, where the source has one.
     * @param  ?string  $phone  Their phone number, as written.
     * @param  ?string  $dateOfBirth  Their day of birth, `Y-m-d`.
     * @param  ?string  $householdReference  The source's id for the household they are in.
     * @param  bool  $paysForHousehold  Whether they pay for that household.
     * @param  ?string  $chatAccount  The id of their account at a chat transport, where the source has one.
     */
    public function __construct(
        public string $outsideId,
        public string $name,
        public ?string $email,
        public ?string $phone,
        public ?string $dateOfBirth,
        public ?string $householdReference,
        public bool $paysForHousehold,
        public ?string $chatAccount = null,
    ) {}

    /**
     * Read a record of people.
     *
     * @param  ImportedRecord  $record  The record.
     * @return self|string The person, or why the record cannot be one, for the list of what was not placed.
     */
    public static function from(ImportedRecord $record): self|string
    {
        $fields = $record->fields;
        $name = ImportFields::text($fields, ImportFields::NAME);
        if ($name === null) {
            return 'It has no name.';
        }
        $dateOfBirth = ImportFields::day($fields, ImportFields::DATE_OF_BIRTH);
        if ($dateOfBirth === false) {
            return 'Its day of birth is not a day.';
        }
        $email = ImportFields::text($fields, ImportFields::EMAIL);
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'Its email address is not one.';
        }

        return new self(
            $record->outsideId,
            $name,
            $email,
            ImportFields::text($fields, ImportFields::PHONE),
            $dateOfBirth,
            ImportFields::text($fields, ImportFields::HOUSEHOLD_REFERENCE),
            ($fields[ImportFields::HOUSEHOLD_PAYER] ?? false) === true,
            ImportFields::text($fields, ImportFields::CHAT_ACCOUNT),
        );
    }
}
