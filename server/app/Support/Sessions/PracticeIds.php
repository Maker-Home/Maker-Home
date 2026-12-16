<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Support\PublicId;

/**
 * The fixed ids of the practice session and of every record under it (docs/design.md EVT-48), the same for every
 * instructor, and the one place the prefix they begin with is read. Each is {@see PublicId::LENGTH} characters of
 * 0-9, A-Z and a-z, the shape {@see PublicId::fromText()} takes, and begins with {@see self::PREFIX}: the prefix,
 * a word of three letters for the type of record, and a number of three digits. No record is ever given an id
 * that begins so: {@see PublicId::fromStream()} draws again any id that begins with
 * {@see PublicId::RESERVED_PREFIX}, which this prefix is.
 */
final class PracticeIds
{
    /** What every id of the practice session begins with. */
    public const string PREFIX = PublicId::RESERVED_PREFIX;

    /** The class. */
    public const string EVENT = 'p0Cls000';

    /** Its program. */
    public const string PROGRAM = 'p0Prg000';

    /** The certification its program grants. */
    public const string CERTIFICATION = 'p0Crt000';

    /** The document a person of the class has left to sign. */
    public const string DOCUMENT = 'p0Doc000';

    /** The one pricing level of its program. */
    public const string PRICING_LEVEL = 'p0Lvl000';

    /** The organization's place it is held at. */
    public const string AREA = 'p0Are000';

    /** The change request asked of it. */
    public const string CHANGE_REQUEST = 'p0Crq000';

    /** The broadcast that Message the class makes. */
    public const string BROADCAST = 'p0Bct000';

    /** The receipt of a reimbursement request. */
    public const string RECEIPT = 'p0Rct000';

    /** The word of a numbered person. */
    public const string PERSON = 'Per';

    /** The word of a numbered registration. */
    public const string REGISTRATION = 'Reg';

    /** The word of a numbered check-in. */
    public const string CHECK_IN = 'Chk';

    /** The word of a numbered walk-in code. */
    public const string WALK_IN_CODE = 'Wlk';

    /** The word of a numbered signature request. */
    public const string SIGNATURE = 'Sig';

    /** The word of a numbered change request. */
    public const string CHANGE = 'Chg';

    /** The word of a numbered reimbursement request. */
    public const string REIMBURSEMENT = 'Rmb';

    /** The word of a numbered receipt. */
    public const string NUMBERED_RECEIPT = 'Rcp';

    /** The word of a numbered photo. */
    public const string PHOTO = 'Pho';

    /** The word of a numbered message. */
    public const string MESSAGE = 'Msg';

    /**
     * Whether an id is one of the practice session's.
     *
     * @param  string  $id  The id as it arrived.
     */
    public static function is(string $id): bool
    {
        return strlen($id) === PublicId::LENGTH && str_starts_with($id, self::PREFIX);
    }

    /**
     * One of the practice session's ids, as a public id.
     *
     * @param  string  $id  The id, one of this class's or a numbered one.
     *
     * @throws \InvalidArgumentException When it is not the shape of an id, or not a practice id.
     */
    public static function id(string $id): PublicId
    {
        $made = PublicId::fromText($id);
        if (! $made instanceof PublicId || ! self::is($id)) {
            throw new \InvalidArgumentException('A practice id is '.PublicId::LENGTH.' characters of 0-9, A-Z and a-z that begin with the prefix.');
        }

        return $made;
    }

    /**
     * The id of the numbered record of one type under the practice session: the prefix, the type's word, and the
     * number, padded with zeros to the length of an id.
     *
     * @param  string  $word  The type's word, one of this class's, as {@see self::PERSON}.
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
            throw new \InvalidArgumentException('A numbered practice id is the prefix, a word and a number in '.PublicId::LENGTH.' characters.');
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
