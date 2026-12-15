<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\ApiClient\Money;
use App\ApiClient\PricingLevel;
use App\ApiClient\Session;
use App\ApiClient\SessionPriceFor;
use App\Support\Admin\MoneyAmount;

/**
 * A session's pricing levels as the pages that register a person draw and send them (docs/design.md EVT-43):
 * where it offers one level, nobody chooses and no page names it; where it offers several, each person
 * being registered chooses one, from the levels the session offers, each with its line of description and
 * the price that person pays (the server's `priceFor`), and a level sold out drawn disabled and marked
 * "Sold out", never left out. Each person's choice is a group of its own, by the person's key, and what
 * was chosen is sent as `pricingLevelIds`, one for each person in the order they are seated. It holds the words and decides nothing the answer does not hold.
 */
final readonly class PricingLevelChoices
{
    /** The field each person's choice is sent in, by the person's key: their id, or {@see SELF}. */
    public const string OF_FIELD = 'pricingLevelOf';

    /** The key of the person alone, where the form names nobody else. */
    public const string SELF = 'self';

    /** What a level whose number is reached says. */
    public const string SOLD_OUT = 'Sold out';

    /**
     * The levels the session offers, those retired left out, in their order.
     *
     * @param  Session  $session  The answer.
     * @return list<PricingLevel>
     */
    public static function offered(Session $session): array
    {
        return array_values(array_filter($session->pricingLevels ?? [], static fn (PricingLevel $level): bool => ! $level->retired));
    }

    /**
     * The session's one level where it offers one, or its first; null where it gives none.
     *
     * @param  Session  $session  The answer.
     */
    public static function first(Session $session): ?PricingLevel
    {
        return self::offered($session)[0] ?? null;
    }

    /**
     * Whether a person chooses a level: the session offers several.
     *
     * @param  Session  $session  The answer.
     */
    public static function several(Session $session): bool
    {
        return $session->severalPricingLevels === true && count(self::offered($session)) > 1;
    }

    /**
     * Whether the session waits by level (docs/design.md EVT-31): it limits its seats by numbers on its levels,
     * so each level with a number has a waiting list of its own and the session has none.
     *
     * @param  Session  $session  The answer.
     */
    public static function waitsByLevel(Session $session): bool
    {
        foreach (self::offered($session) as $level) {
            if ($level->limit !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The levels whose waiting list a person may join now: those offered that have a number and are sold
     * out, in their order; none where the session waits by its own number.
     *
     * @param  Session  $session  The answer.
     * @return list<PricingLevel>
     */
    public static function waitable(Session $session): array
    {
        return array_values(array_filter(self::offered($session), static fn (PricingLevel $level): bool => $level->limit !== null && $level->soldOut === true));
    }

    /**
     * The choices a person is offered, each the level's id, its name, its line of description, what the
     * person pays for a seat of it with its materials, and whether it is sold out; none where the session
     * offers one level.
     *
     * @param  Session  $session  The answer.
     * @param  ?SessionPriceFor  $for  Which of each level's prices the person pays; null for the server's `priceFor`.
     * @return list<array{id: string, name: string, description: ?string, price: ?string, soldOut: bool}>
     */
    public static function options(Session $session, ?SessionPriceFor $for = null): array
    {
        if (! self::several($session)) {
            return [];
        }
        $for ??= $session->priceFor instanceof SessionPriceFor ? $session->priceFor : SessionPriceFor::tryFrom((string) $session->priceFor);
        $options = [];
        foreach (self::offered($session) as $level) {
            $options[] = [
                'id' => $level->id,
                'name' => $level->name ?? '',
                'description' => $level->description,
                'price' => self::price($level, $for),
                'soldOut' => $level->soldOut === true,
            ];
        }

        return $options;
    }

    /**
     * What a person pays for a seat of a level, in words: the seat's price, "Free" where it is nothing,
     * with the materials fee beside it where there is one; null where the level states no price for them.
     *
     * @param  PricingLevel  $level  The level.
     * @param  ?SessionPriceFor  $for  Which of its prices the person pays.
     */
    public static function price(PricingLevel $level, ?SessionPriceFor $for): ?string
    {
        $seat = $for === SessionPriceFor::Member ? $level->memberPrice : ($level->nonmemberPrice ?? $level->memberPrice);
        if ($seat === null) {
            return null;
        }
        $words = self::amount($seat);
        $fee = $level->materialsFee;

        return $fee === null || $fee->amount === 0 ? $words : $words.' + '.MoneyAmount::shown($fee->amount, $fee->currency).' materials';
    }

    /**
     * The level a choice starts on: the first the session offers that is not sold out, or its first; null
     * where it offers one, as nobody chooses then.
     *
     * @param  Session  $session  The answer.
     */
    public static function startingId(Session $session): ?string
    {
        if (! self::several($session)) {
            return null;
        }
        foreach (self::offered($session) as $level) {
            if ($level->soldOut !== true) {
                return $level->id;
            }
        }

        return self::first($session)?->id;
    }

    /**
     * The level chosen for each person, in the order given, as a form sent it under {@see OF_FIELD} by
     * each person's key, or as the choice starts where none was sent for them; none where the session offers
     * one level, so nothing is sent.
     *
     * @param  Session  $session  The answer.
     * @param  array<array-key, mixed>|string|null  $sent  What the form sent under {@see OF_FIELD}, or what the last press left of it.
     * @param  list<string>  $keys  Each person's key, in the order they are seated: {@see SELF} for the person who registers, or another person's id.
     * @return list<string>
     */
    public static function chosenFor(Session $session, mixed $sent, array $keys): array
    {
        $starting = self::startingId($session);
        if ($starting === null) {
            return [];
        }
        $sent = is_array($sent) ? $sent : [];

        return array_map(static fn (string $key): string => is_string($sent[$key] ?? null) && $sent[$key] !== '' ? $sent[$key] : $starting, $keys);
    }

    /**
     * The levels a form sent for each person, in the order given, by each person's key; none where any is
     * missing, as for a session with one level, so nothing is sent and the server gives its one level or
     * says a choice is needed.
     *
     * @param  array<array-key, mixed>|string|null  $sent  What the form sent under {@see OF_FIELD}.
     * @param  list<string>  $keys  Each person's key, in the order they are seated.
     * @return list<string>
     */
    public static function sentFor(mixed $sent, array $keys): array
    {
        $chosen = [];
        foreach ($keys as $key) {
            $id = is_array($sent) ? ($sent[$key] ?? null) : null;
            if (! is_string($id) || $id === '') {
                return [];
            }
            $chosen[] = $id;
        }

        return $chosen;
    }

    /**
     * An amount as the pages write it, "Free" for nothing.
     *
     * @param  Money  $money  The amount.
     */
    private static function amount(Money $money): string
    {
        return $money->amount === 0 ? 'Free' : MoneyAmount::shown($money->amount, $money->currency);
    }
}
