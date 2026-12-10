<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Support\PublicId;

/**
 * The fixed ids of the practice class and of every record under it (docs/design.md EVT-48), the same for every
 * instructor, and the one place the prefix they begin with is read. Each is 22 characters of 0-9, A-Z and a-z,
 * the shape {@see PublicId::fromText()} takes, and begins with {@see self::PREFIX}. No record is ever given an id
 * that begins so: {@see PublicId::fromBits()} writes 128 bits as 22 base62 digits, the most significant first, so
 * the first digit of an id it makes is at most `7`, and `p` is never one.
 */
final class PracticeIds
{
    /** What every id of the practice class begins with. */
    public const string PREFIX = 'practice';

    /** The class. */
    public const string EVENT = 'practiceClass000000000';

    /** Its one meeting. */
    public const string MEETING = 'practiceMeeting0000000';

    /** Its course. */
    public const string COURSE = 'practiceCourse00000000';

    /** The certification its course grants. */
    public const string CERTIFICATION = 'practiceCertification0';

    /** The document a person of the class has left to sign. */
    public const string DOCUMENT = 'practiceDocument000000';

    /** The one pricing level of its course. */
    public const string PRICING_LEVEL = 'practicePricingLevel00';

    /** The organization's place it is held at. */
    public const string AREA = 'practiceArea0000000000';

    /** The change request asked of it. */
    public const string CHANGE_REQUEST = 'practiceChangeRequest0';

    /** The broadcast that Message the class makes. */
    public const string BROADCAST = 'practiceBroadcast00000';

    /** The receipt of a reimbursement request. */
    public const string RECEIPT = 'practiceReceipt0000000';

    /**
     * Whether an id is one of the practice class's.
     *
     * @param  string  $id  The id as it arrived.
     */
    public static function is(string $id): bool
    {
        return strlen($id) === PublicId::LENGTH && str_starts_with($id, self::PREFIX);
    }

    /**
     * One of the practice class's ids, as a public id.
     *
     * @param  string  $id  The id, one of this class's or a numbered one.
     *
     * @throws \InvalidArgumentException When it is not the shape of an id, or not a practice id.
     */
    public static function id(string $id): PublicId
    {
        $made = PublicId::fromText($id);
        if (! $made instanceof PublicId || ! self::is($id)) {
            throw new \InvalidArgumentException('A practice id is 22 characters of 0-9, A-Z and a-z that begin with the prefix.');
        }

        return $made;
    }

    /**
     * The id of the numbered record of one type under the practice class: the prefix, the type's word, and the
     * number, padded with zeros to the length of an id.
     *
     * @param  string  $word  The type's word, as `Person` or `CheckIn`.
     * @param  int  $number  Which, from 1.
     *
     * @throws \InvalidArgumentException When the word and the number do not fit in an id.
     */
    public static function numbered(string $word, int $number): string
    {
        $head = self::PREFIX.$word;
        $digits = (string) $number;
        $padding = PublicId::LENGTH - strlen($head) - strlen($digits);
        if ($padding < 0 || preg_match('/^[A-Za-z]+$/', $word) !== 1 || $number < 1) {
            throw new \InvalidArgumentException('A numbered practice id is the prefix, a word and a number in 22 characters.');
        }

        return $head.str_repeat('0', $padding).$digits;
    }

    /**
     * The number of a numbered record of one type, or null where the id is not one of that type.
     *
     * @param  string  $word  The type's word.
     * @param  string  $id  The id.
     */
    public static function numberOf(string $word, string $id): ?int
    {
        $head = self::PREFIX.$word;
        if (! self::is($id) || ! str_starts_with($id, $head) || preg_match('/^[0-9]+$/', substr($id, strlen($head))) !== 1) {
            return null;
        }
        $number = (int) substr($id, strlen($head));

        return $number > 0 && self::numbered($word, $number) === $id ? $number : null;
    }
}
