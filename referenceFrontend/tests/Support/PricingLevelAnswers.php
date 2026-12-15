<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A program's or a session's pricing levels as readProgram and readSession answer them (docs/design.md EVT-43),
 * for the tests that script those answers: one level with no name, as a record with one level has, or
 * several, each with its name. A test scripts each through a transport that holds it to the contract.
 */
final class PricingLevelAnswers
{
    /** The id of the one level, or the first of several. */
    public const string ID = 'LevelLevelLevelLevel01';

    /** The etag every level here carries. */
    public const string ETAG = '"r3f1a5c7e9b2d4f6a8c0e2b4d6f8a0c2e"';

    /**
     * One level, as the only one of a record: its prices, and no name, description or number.
     *
     * @param  ?array<string, mixed>  $member  A member's price; null for none.
     * @param  ?array<string, mixed>  $nonmember  A nonmember's price; null for none.
     * @param  ?array<string, mixed>  $fee  The materials fee; null for none.
     * @return list<array<string, mixed>>
     */
    public static function one(?array $member, ?array $nonmember = null, ?array $fee = null): array
    {
        return [self::level(self::ID, null, $member, $nonmember, $fee)];
    }

    /**
     * One level, whole.
     *
     * @param  string  $id  Its id.
     * @param  ?string  $name  Its name; null for none.
     * @param  ?array<string, mixed>  $member  A member's price; null for none.
     * @param  ?array<string, mixed>  $nonmember  A nonmember's price; null for none.
     * @param  ?array<string, mixed>  $fee  The materials fee; null for none.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults, as the contract names them.
     * @return array<string, mixed>
     */
    public static function level(string $id, ?string $name, ?array $member, ?array $nonmember = null, ?array $fee = null, array $fields = []): array
    {
        return [
            'etag' => self::ETAG,
            'id' => $id,
            'name' => $name,
            'description' => null,
            'memberPrice' => $member,
            'nonmemberPrice' => $nonmember,
            'materialsFee' => $fee,
            'limit' => null,
            'retired' => false,
            ...$fields,
        ];
    }

    /**
     * The level a registration names, as a registration and a row of a roster answer it: the one level,
     * which a reference names "Standard" where it has no name of its own.
     *
     * @param  ?string  $name  Its name; null for none.
     * @param  string  $id  Its id.
     * @return array<string, mixed>
     */
    public static function summary(?string $name = null, string $id = self::ID): array
    {
        return ['etag' => self::ETAG, 'id' => $id, 'name' => $name ?? 'Standard'];
    }
}
