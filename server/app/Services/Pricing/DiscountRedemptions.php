<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\DiscountRedemption;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * The uses of discount codes (docs/design.md PAY-17; the plan's decision 11): whether a code may be used
 * by a payer on a day, its use claimed by the order of a charge, and a claim released where that order
 * is dropped or fails. It is the one judge of a code's limits, for the price rule and for the claim alike.
 *
 * A claim is made in the transaction that orders the charge, under a lock on the code's row, so of two
 * orders that claim a code's last use one is refused when it is ordered, and the charge is never made at
 * a price the code no longer gives. One order claims a code once: the same claim made again answers the
 * claim it made, so a repeated order uses the code once. A released claim is no use; nothing is deleted.
 *
 * Whatever makes a code unusable, the answer is the one refusal `codeRefused`, with the same words, and
 * the same reads are made for a code that does not exist, so a stranger guessing codes learns nothing of
 * which exist. The operation that takes a code from the public counts each refused one as a wrong guess.
 *
 * It is also the part's holder of references to people, for a merge: the person a code is for and the
 * payer of a claim move to the person kept (MEM-14).
 */
final readonly class DiscountRedemptions implements PersonReferenceHolder
{
    /**
     * @param  ConnectionInterface  $database  The transaction a claim must be made in.
     * @param  ClockInterface  $clock  When a claim is released.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ClockInterface $clock,
    ) {}

    /**
     * A code by what a payer typed, or null.
     *
     * @param  string  $typed  The code as typed, in any case.
     */
    public function findByCode(string $typed): ?DiscountCode
    {
        return DiscountCode::query()->where('code', DiscountCodes::normalized($typed))->first();
    }

    /**
     * A payer by their public id, or null.
     *
     * @param  ?string  $publicId  The id; null for a payer not on record.
     */
    public function payer(?string $publicId): ?Person
    {
        return $publicId === null ? null : Person::query()->where('public_id', $publicId)->first();
    }

    /**
     * Whether a code may be used by a payer on a day: it exists, the day is within its days, it is for
     * anyone or for this payer, it has uses left in all, and this payer has uses of it left. A payer not
     * on record may use a code for anyone; their own uses are counted when the charge is ordered.
     *
     * @param  ?DiscountCode  $code  The code; null for one that does not exist, which is never usable.
     * @param  ?Person  $payer  Who would pay; null for a payer not on record.
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function usable(?DiscountCode $code, ?Person $payer, string $day): bool
    {
        // The same two counts are read whatever the code, so a code that does not exist takes as long.
        $codeId = $code === null ? 0 : $code->id;
        $used = DiscountRedemption::query()->where('discount_code_id', $codeId)->whereNull('released_at')->count();
        $usedByPayer = DiscountRedemption::query()->where('discount_code_id', $codeId)->whereNull('released_at')->where('person_id', $payer === null ? 0 : $payer->id)->count();
        if ($code === null) {
            return false;
        }

        return $day >= $code->starts_on
            && ($code->ends_on === null || $day <= $code->ends_on)
            && ($code->for_person_id === null || $code->for_person_id === $payer?->id)
            && ($code->uses_allowed === null || $used < $code->uses_allowed)
            && ($code->uses_per_person === null || $payer === null || $usedByPayer < $code->uses_per_person);
    }

    /**
     * Claim one use of a code for the order of a charge, in the transaction that orders it. The same order
     * claiming the same code again is answered the claim it made.
     *
     * @param  string  $typed  The code as the payer typed it.
     * @param  Person  $payer  Who pays.
     * @param  string  $orderReference  The order's own reference, such as its charge's public id.
     * @param  string  $day  The day the price was worked out for, `Y-m-d`.
     * @return DiscountRedemption|Refusal A refusal with code `codeRefused` where the code is unknown, outside
     *                                    its days, not for this payer, used up, or claimed by this order and
     *                                    released.
     *
     * @throws \LogicException When no transaction is open: a claim stands or falls with its order.
     */
    public function claim(string $typed, Person $payer, string $orderReference, string $day): DiscountRedemption|Refusal
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('A discount code is claimed in the transaction that orders the charge.');
        }
        $code = DiscountCode::query()->where('code', DiscountCodes::normalized($typed))->lockForUpdate()->first();
        if ($code !== null) {
            $claimed = DiscountRedemption::query()->where('discount_code_id', $code->id)->where('order_reference', $orderReference)->first();
            if ($claimed !== null) {
                return $claimed->released_at === null ? $claimed : self::refused();
            }
        }
        if (! $this->usable($code, $payer, $day) || $code === null) {
            return self::refused();
        }
        $claim = new DiscountRedemption(['discount_code_id' => $code->id, 'person_id' => $payer->id, 'order_reference' => $orderReference]);
        $claim->save();

        return $claim;
    }

    /**
     * Release every claim an order made, where the order was dropped or failed, so each use is free again.
     * A claim released already is left as it is.
     *
     * @param  string  $orderReference  The order's own reference.
     * @return int How many claims were released now.
     *
     * @throws \LogicException When no transaction is open: a release stands or falls with the order's end.
     */
    public function release(string $orderReference): int
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('A claim is released in the transaction that records its order\'s end.');
        }
        $released = 0;
        foreach (DiscountRedemption::query()->where('order_reference', $orderReference)->whereNull('released_at')->orderBy('id')->lockForUpdate()->get() as $claim) {
            $claim->released_at = CarbonImmutable::instance($this->clock->now());
            $claim->save();
            $released++;
        }

        return $released;
    }

    /**
     * Nothing here stops a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the person a code is for, and the payer of each claim, to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from->id, $merge->to->id];
        foreach (DiscountCode::query()->where('for_person_id', $from)->orderBy('id')->get() as $code) {
            $code->for_person_id = $to;
            $code->save();
        }
        foreach (DiscountRedemption::query()->where('person_id', $from)->orderBy('id')->get() as $claim) {
            $claim->person_id = $to;
            $claim->save();
        }
    }

    /**
     * The one refusal of a code that cannot be used, whatever the reason.
     */
    public static function refused(): Refusal
    {
        return new Refusal(RefusalCode::CodeRefused, 'This code cannot be used.', 'The code is unknown, outside its days, not for this payer, or used up.', ['code' => 'This code cannot be used.']);
    }
}
