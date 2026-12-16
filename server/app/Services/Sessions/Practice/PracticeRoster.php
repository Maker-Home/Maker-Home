<?php

declare(strict_types=1);

namespace App\Services\Sessions\Practice;

use App\Enums\Agreements\AgreementSigner;
use App\Support\Sessions\PracticeIds;

/**
 * What the practice session is (docs/design.md EVT-48): its words, and its made-up people, each named for the case
 * they start in. Nothing here is a record, and nobody here is a person on file.
 *
 * - Person with guests brings three guests.
 * - Person yet to sign has the class's document left to sign, and arrives and waits to sign it (AGR-6).
 * - Person under 18 has signed it, and a parent or guardian has still to sign it (AGR-8).
 * - Person with a photo has a roster photo, a drawing kept with the server's own files (MEM-13).
 * - Person who wrote to you has written to the instructor about their registration (EVT-46).
 * - Sample Person is the one scans find.
 * - Walk-in Person joins by the walk-in (EVT-40), and is on the roster only once they have.
 */
final class PracticeRoster
{
    /** The session's title, its program's name. */
    public const string TITLE = 'Practice session';

    /** The program's description, until the instructor changes it for the day. */
    public const string DESCRIPTION = 'A class of made-up people on which to learn the teacher card. Nothing here is saved, charged or sent.';

    /** The certification the program grants. */
    public const string CERTIFICATION = 'Practice certification';

    /** The document the class asks to be signed. */
    public const string DOCUMENT = 'Practice agreement';

    /** The document's text. */
    public const string DOCUMENT_TEXT = 'This agreement stands for what a class asks to be signed. Nobody signs it: it is the practice session\'s own.';

    /** The place the session is held at. */
    public const string AREA = 'Practice room';

    /** What the first message of Person who wrote to you says. */
    public const string WRITTEN = 'Hello! Can I bring my own safety glasses?';

    /** The made-up address the people's addresses on record stand for, of which a roster shows a part. */
    public const string ADDRESS = 'person@example.org';

    /** The person scans find. */
    public const string SAMPLE = 'sample';

    /** The person with the document left to sign. */
    public const string NOT_SIGNED = 'notSigned';

    /** The person under 18. */
    public const string MINOR = 'minor';

    /** The person who joins by the walk-in. */
    public const string WALK_IN = 'walkIn';

    /** The person who brings guests. */
    public const string GUESTS = 'guests';

    /** The person with a roster photo. */
    public const string PHOTO = 'photo';

    /** The person who wrote to the instructor. */
    public const string WROTE = 'wrote';

    /** The people, in the order they registered: each one's number, name and guests, and what they have left to sign of the class's document, by whom. */
    private const array PEOPLE = [
        self::GUESTS => ['number' => 1, 'name' => 'Person with guests', 'guests' => 3],
        self::NOT_SIGNED => ['number' => 2, 'name' => 'Person yet to sign', 'guests' => 0],
        self::MINOR => ['number' => 3, 'name' => 'Person under 18', 'guests' => 0],
        self::PHOTO => ['number' => 4, 'name' => 'Person with a photo', 'guests' => 0],
        self::WROTE => ['number' => 5, 'name' => 'Person who wrote to you', 'guests' => 0],
        self::SAMPLE => ['number' => 6, 'name' => 'Sample Person', 'guests' => 0],
        self::WALK_IN => ['number' => 7, 'name' => 'Walk-in Person', 'guests' => 0],
    ];

    /**
     * Every person's key, in the order they registered.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::PEOPLE);
    }

    /**
     * A person's name.
     *
     * @param  string  $key  The person.
     */
    public static function name(string $key): string
    {
        return self::PEOPLE[$key]['name'];
    }

    /**
     * How many guests a person brings.
     *
     * @param  string  $key  The person.
     */
    public static function guests(string $key): int
    {
        return self::PEOPLE[$key]['guests'];
    }

    /**
     * The parts the class's document takes for a person: the person alone, and for a person under 18 a parent
     * or guardian as well.
     *
     * @param  string  $key  The person.
     * @return list<AgreementSigner>
     */
    public static function signers(string $key): array
    {
        return $key === self::MINOR ? [AgreementSigner::Person, AgreementSigner::Guardian] : [AgreementSigner::Person];
    }

    /**
     * Who still signs the class's document for a person as the session starts: the person yet to sign, and a
     * parent or guardian of the person under 18; nobody for anyone else.
     *
     * @param  string  $key  The person.
     * @return list<AgreementSigner>
     */
    public static function stillToSign(string $key): array
    {
        return match ($key) {
            self::NOT_SIGNED => [AgreementSigner::Person],
            self::MINOR => [AgreementSigner::Guardian],
            default => [],
        };
    }

    /**
     * A person's id.
     *
     * @param  string  $key  The person.
     */
    public static function personId(string $key): string
    {
        return PracticeIds::numbered(PracticeIds::PERSON, self::PEOPLE[$key]['number']);
    }

    /**
     * A person's registration's id.
     *
     * @param  string  $key  The person.
     */
    public static function registrationId(string $key): string
    {
        return PracticeIds::numbered(PracticeIds::REGISTRATION, self::PEOPLE[$key]['number']);
    }

    /**
     * The id of a person's check-in at the class.
     *
     * @param  string  $key  The person.
     */
    public static function checkInId(string $key): string
    {
        return PracticeIds::numbered(PracticeIds::CHECK_IN, self::PEOPLE[$key]['number']);
    }

    /**
     * The row key a person stands for in memory, which no row of the database has.
     *
     * @param  string  $key  The person.
     */
    public static function rowKey(string $key): int
    {
        return -self::PEOPLE[$key]['number'];
    }

    /**
     * The person a registration's id names; null for none.
     *
     * @param  string  $registrationId  The id.
     */
    public static function ofRegistration(string $registrationId): ?string
    {
        return self::byNumber(PracticeIds::numberOf(PracticeIds::REGISTRATION, $registrationId));
    }

    /**
     * The person a check-in's id names; null for none.
     *
     * @param  string  $checkInId  The id.
     */
    public static function ofCheckIn(string $checkInId): ?string
    {
        return self::byNumber(PracticeIds::numberOf(PracticeIds::CHECK_IN, $checkInId));
    }

    /**
     * The person of a number; null for none.
     *
     * @param  ?int  $number  The number.
     */
    private static function byNumber(?int $number): ?string
    {
        foreach (self::PEOPLE as $key => $person) {
            if ($person['number'] === $number) {
                return $key;
            }
        }

        return null;
    }
}
