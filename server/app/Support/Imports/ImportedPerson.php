<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Support\AccessCards\AccessCardNumber;

/**
 * A person as a source gives them (MIG-2), read from a record by {@see ImportFields}. The access cards a
 * record names are read at once as {@see AccessCardNumber}s, which hide their number
 * from a dump and cannot be serialized, and are never kept as text. A value that is not a card number's
 * shape gives no card, and only the field it was in is kept, so the run can say that it was unreadable.
 */
final readonly class ImportedPerson
{
    /**
     * @param  string  $externalId  The source's id for them.
     * @param  string  $name  Their name, as one text.
     * @param  ?string  $email  Their email address, where the source has one.
     * @param  ?string  $phone  Their phone number, as written.
     * @param  ?string  $dateOfBirth  Their day of birth, `Y-m-d`.
     * @param  ?string  $householdReference  The source's id for the household they are in.
     * @param  bool  $paysForHousehold  Whether they pay for that household.
     * @param  ?string  $chatAccount  The id of their account at a chat transport, where the source has one.
     * @param  bool  $householdGiven  Whether the record carried the household's field at all: one that did
     *                                not says nothing of a household, and is never read as leaving one.
     * @param  ?string  $householdSince  The first day of their place in the household, `Y-m-d`, where the source gives one.
     * @param  ?string  $subscriptionReference  The payment company's own id for a subscription it runs itself
     *                                          for their membership, where the source has one.
     * @param  ?string  $subscriptionPayerEmail  The payer's email address at the payment company, as the
     *                                           source gives it, where it has one; unchecked.
     * @param  array<string, ?string>  $groups  The source's id of each group they are in there, with the
     *                                          first day they were in it as the source gives it, unchecked,
     *                                          or null where it gives none.
     * @param  array<string, AccessCardNumber>  $accessCards  Each access card the record names, by the import's
     *                                                        field it was in, the first then the second; a
     *                                                        second of the same number as the first is left out.
     * @param  array<string, string>  $unreadableAccessCards  Each of the import's fields that gave a value that
     *                                                        is not a card number's shape, so gave no card, with
     *                                                        that value as the source gives it, for the line
     *                                                        that lists it alone (ACC-6).
     * @param  array<string, ?string>  $signatures  This system's id of each agreement the source holds their
     *                                              signature of, with the day it says it was signed, unchecked,
     *                                              or null where it gives none.
     */
    public function __construct(
        public string $externalId,
        public string $name,
        public ?string $email,
        public ?string $phone,
        public ?string $dateOfBirth,
        public ?string $householdReference,
        public bool $paysForHousehold,
        public ?string $chatAccount = null,
        public bool $householdGiven = true,
        public ?string $householdSince = null,
        public ?string $subscriptionReference = null,
        public ?string $subscriptionPayerEmail = null,
        public array $groups = [],
        public array $accessCards = [],
        public array $unreadableAccessCards = [],
        public array $signatures = [],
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
            return 'They have no name at the source, so their record is not brought.';
        }
        $dateOfBirth = ImportFields::day($fields, ImportFields::DATE_OF_BIRTH);
        if ($dateOfBirth === false) {
            return 'Their day of birth at the source is not a day, so their record is not brought.';
        }
        $since = ImportFields::day($fields, ImportFields::HOUSEHOLD_SINCE);
        if ($since === false) {
            return 'Their first day in their household at the source is not a day, so their record is not brought.';
        }
        $email = ImportFields::text($fields, ImportFields::EMAIL);
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'Their email address at the source is not an email address, so their record is not brought.';
        }

        return new self(
            $record->externalId,
            $name,
            $email,
            ImportFields::text($fields, ImportFields::PHONE),
            $dateOfBirth,
            ImportFields::text($fields, ImportFields::HOUSEHOLD_REFERENCE),
            ($fields[ImportFields::HOUSEHOLD_PAYER] ?? false) === true,
            ImportFields::text($fields, ImportFields::CHAT_ACCOUNT),
            array_key_exists(ImportFields::HOUSEHOLD_REFERENCE, $fields),
            $since,
            ImportFields::text($fields, ImportFields::SUBSCRIPTION_REFERENCE),
            ImportFields::text($fields, ImportFields::SUBSCRIPTION_PAYER_EMAIL),
            self::groupsOf($fields),
            ...self::accessCardsOf($fields),
            signatures: self::signaturesOf($fields),
        );
    }

    /**
     * The access cards a record names, each read at once as a number, and the fields whose value is not a
     * number's shape, with that value. A field the record does not carry, or carries empty, names no card.
     *
     * @param  array<string, string|int|float|bool|null>  $fields  The record's fields.
     * @return array{accessCards: array<string, AccessCardNumber>, unreadableAccessCards: array<string, string>}
     */
    private static function accessCardsOf(array $fields): array
    {
        $cards = [];
        $unreadable = [];
        foreach (ImportFields::ACCESS_CARDS as $field) {
            $value = $fields[$field] ?? null;
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }
            $text = ImportFields::text($fields, $field);
            $number = $text === null ? null : AccessCardNumber::parse($text);
            if ($number === null) {
                $unreadable[$field] = $text ?? (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);

                continue;
            }
            $same = false;
            foreach ($cards as $card) {
                $same = $same || $card->text() === $number->text();
            }
            if (! $same) {
                $cards[$field] = $number;
            }
        }

        return ['accessCards' => $cards, 'unreadableAccessCards' => $unreadable];
    }

    /**
     * The agreements a record says the source holds the person's signature of, each once, from
     * `signatures.0` to the first gap, at most {@see ImportFields::MOST_ITEMS}, with the day given for the
     * first of each.
     *
     * @param  array<string, string|int|float|bool|null>  $fields  The record's fields.
     * @return array<string, ?string>
     */
    private static function signaturesOf(array $fields): array
    {
        $signatures = [];
        for ($index = 0; $index < ImportFields::MOST_ITEMS && array_key_exists(ImportFields::signatureField($index), $fields); $index++) {
            $agreement = ImportFields::text($fields, ImportFields::signatureField($index));
            if ($agreement !== null && ! array_key_exists($agreement, $signatures)) {
                $signatures[$agreement] = ImportFields::text($fields, ImportFields::signatureDayField($index));
            }
        }

        return $signatures;
    }

    /**
     * The groups a record says the person is in, each once, from `groups.0` to the first gap, at most
     * {@see ImportFields::MOST_ITEMS}.
     *
     * @param  array<string, string|int|float|bool|null>  $fields  The record's fields.
     * @return array<string, ?string>
     */
    private static function groupsOf(array $fields): array
    {
        $groups = [];
        for ($index = 0; $index < ImportFields::MOST_ITEMS && array_key_exists(ImportFields::groupField($index), $fields); $index++) {
            $group = ImportFields::text($fields, ImportFields::groupField($index));
            if ($group !== null && ! array_key_exists($group, $groups)) {
                $groups[$group] = ImportFields::text($fields, ImportFields::groupSinceField($index));
            }
        }

        return $groups;
    }
}
