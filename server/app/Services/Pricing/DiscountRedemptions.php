<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Pricing\ClaimingOrderKind;
use App\Models\People\Person;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\DiscountRedemption;
use App\Support\People\PersonMerge;
use App\Support\Pricing\ClaimingOrder;
use App\Support\Pricing\ClaimingOrders;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * The uses of discount codes (docs/design.md PAY-17; the plan's decision 11): whether a code may be used
 * by a payer on a day, its use claimed by an order, and a claim released where that order is dropped or
 * fails, or by an admin. It is the one judge of a code's limits and of what counts as a use, for the
 * price rule, the claim and the count a code is answered with alike.
 *
 * A claim names its order by kind and reference ({@see ClaimingOrder}). It counts as a use while it is not
 * released and its order is live, as the part that makes orders of the kind answers ({@see ClaimingOrders});
 * a claim written before claims named their kind always counts. So the claim of an order that never ended
 * stops holding its use when the order is dead, without a sweep, and a use is never given twice while the
 * order may still be charged. An order that asks a price names itself, and its own claim is left out of
 * both counts, so claiming first and pricing after answers the price the claim was made at.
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
    /** The most standing claims a code is answered with, the newest first. */
    public const int CLAIMS_SHOWN = 200;

    /**
     * @param  ConnectionInterface  $database  The transaction a claim must be made in.
     * @param  ClockInterface  $clock  When a claim is released.
     * @param  PersonRecords  $people  Finds a payer who stands.
     * @param  ClaimingOrders  $orders  Whether each claim's order is live.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ClockInterface $clock,
        private PersonRecords $people,
        private ClaimingOrders $orders,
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
     * A payer who stands, by their public id, or null.
     *
     * @param  ?string  $publicId  The id; null for a payer not on record.
     * @return ?Person Null also for an id that names nobody or a person merged into another, who is priced as
     *                 a payer not on record.
     */
    public function payer(?string $publicId): ?Person
    {
        return $publicId === null ? null : $this->people->find($publicId);
    }

    /**
     * Whether a code may be used by a payer on a day: it exists and was not ended, the day is within its
     * days, it is for anyone or for this payer, it has uses left in all, and this payer has uses of it
     * left. A payer not on record may use a code for anyone; their own uses are counted when the charge is
     * ordered.
     *
     * @param  ?DiscountCode  $code  The code; null for one that does not exist, which is never usable.
     * @param  ?Person  $payer  Who would pay; null for a payer not on record.
     * @param  string  $day  The day, `Y-m-d`.
     * @param  ?ClaimingOrder  $asking  The order that asks, whose own claim is not counted; null for none.
     */
    public function usable(?DiscountCode $code, ?Person $payer, string $day, ?ClaimingOrder $asking = null): bool
    {
        // The same read is made whatever the code, so a code that does not exist takes as long.
        $counting = $this->counting([$code === null ? 0 : $code->id], $asking);
        if ($code === null) {
            return false;
        }
        $usedByPayer = count(array_filter($counting, static fn (DiscountRedemption $claim): bool => $claim->person_id === $payer?->id));

        return $code->ended_at === null
            && $day >= $code->starts_on
            && ($code->ends_on === null || $day <= $code->ends_on)
            && ($code->for_person_id === null || $code->for_person_id === $payer?->id)
            && ($code->uses_allowed === null || count($counting) < $code->uses_allowed)
            && ($code->uses_per_person === null || $payer === null || $usedByPayer < $code->uses_per_person);
    }

    /**
     * How many times each code is used: its claims that count.
     *
     * @param  list<DiscountCode>  $codes  The codes.
     * @return array<int, int> By the codes' row keys.
     */
    public function uses(array $codes): array
    {
        $uses = [];
        foreach ($codes as $code) {
            $uses[$code->id] = 0;
        }
        if ($uses === []) {
            return [];
        }
        foreach ($this->counting(array_keys($uses), null) as $claim) {
            $uses[$claim->discount_code_id]++;
        }

        return $uses;
    }

    /**
     * A code's claims not released, the newest first, at most {@see self::CLAIMS_SHOWN}, each with whether
     * it counts as a use: one whose order is no longer live does not.
     *
     * @param  DiscountCode  $code  The code.
     * @return list<array{claim: DiscountRedemption, counts: bool}>
     */
    public function standingClaims(DiscountCode $code): array
    {
        $claims = array_values(DiscountRedemption::query()->where('discount_code_id', $code->id)->whereNull('released_at')
            ->orderByDesc('id')->limit(self::CLAIMS_SHOWN)->get()->all());
        $counting = array_map(static fn (DiscountRedemption $claim): int => $claim->id, $this->live($claims));

        return array_map(static fn (DiscountRedemption $claim): array => ['claim' => $claim, 'counts' => in_array($claim->id, $counting, true)], $claims);
    }

    /**
     * A claim by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function findClaim(string $publicId): ?DiscountRedemption
    {
        return DiscountRedemption::query()->where('public_id', $publicId)->first();
    }

    /**
     * The public ids each claim names: its payer's and its code's, read in two queries for any number.
     *
     * @param  list<DiscountRedemption>  $claims  The claims.
     * @return array<int, array{payer: string, code: string}> By the claims' row keys.
     */
    public function publicIdsOf(array $claims): array
    {
        $people = Person::query()->whereIn('id', array_map(static fn (DiscountRedemption $claim): int => $claim->person_id, $claims))->pluck('public_id', 'id')->all();
        $codes = DiscountCode::query()->whereIn('id', array_map(static fn (DiscountRedemption $claim): int => $claim->discount_code_id, $claims))->pluck('public_id', 'id')->all();
        $ids = [];
        foreach ($claims as $claim) {
            $ids[$claim->id] = ['payer' => (string) $people[$claim->person_id], 'code' => (string) $codes[$claim->discount_code_id]];
        }

        return $ids;
    }

    /**
     * Claim one use of a code for an order, in the transaction that orders it. The same order claiming the
     * same code again is answered the claim it made.
     *
     * @param  string  $typed  The code as the payer typed it.
     * @param  Person  $payer  Who pays.
     * @param  ClaimingOrder  $order  The order, by its kind and its own reference.
     * @param  string  $day  The day the price was worked out for, `Y-m-d`.
     * @return DiscountRedemption|Refusal A refusal with code `codeRefused` where the code is unknown, ended,
     *                                    outside its days, not for this payer, used up, or claimed by this
     *                                    order and released.
     *
     * @throws \LogicException When no transaction is open: a claim stands or falls with its order.
     */
    public function claim(string $typed, Person $payer, ClaimingOrder $order, string $day): DiscountRedemption|Refusal
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('A discount code is claimed in the transaction that orders the charge.');
        }
        $code = DiscountCode::query()->where('code', DiscountCodes::normalized($typed))->lockForUpdate()->first();
        if ($code !== null) {
            $claimed = DiscountRedemption::query()->where('discount_code_id', $code->id)
                ->where('order_kind', $order->kind->value)->where('order_reference', $order->reference)->first();
            if ($claimed !== null) {
                return $claimed->released_at === null ? $claimed : self::refused();
            }
        }
        if (! $this->usable($code, $payer, $day) || $code === null) {
            return self::refused();
        }
        $claim = new DiscountRedemption(['discount_code_id' => $code->id, 'person_id' => $payer->id, 'order_kind' => $order->kind, 'order_reference' => $order->reference]);
        $claim->save();

        return $claim;
    }

    /**
     * Release every claim an order made, where the order was dropped or failed, so each use is free again.
     * A claim released already is left as it is.
     *
     * @param  ClaimingOrder  $order  The order, by its kind and its own reference.
     * @return int How many claims were released now.
     *
     * @throws \LogicException When no transaction is open: a release stands or falls with the order's end.
     */
    public function release(ClaimingOrder $order): int
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('A claim is released in the transaction that records its order\'s end.');
        }
        $released = 0;
        $claims = DiscountRedemption::query()->where('order_kind', $order->kind->value)->where('order_reference', $order->reference)
            ->whereNull('released_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($claims as $claim) {
            $this->releaseLocked($claim);
            $released++;
        }

        return $released;
    }

    /**
     * Release one claim, as an admin frees a use its order holds: audited as every change is. A claim
     * released already is answered as it is.
     *
     * @param  DiscountRedemption  $claim  The claim; it is given the stored values after the release.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function releaseClaim(DiscountRedemption $claim): DiscountRedemption
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('A claim is released in a transaction.');
        }
        $stored = DiscountRedemption::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();
        if ($stored->released_at === null) {
            $this->releaseLocked($stored);
        }
        $claim->setRawAttributes($stored->getAttributes(), true);

        return $claim;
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

    /**
     * The claims of some codes that count as uses: not released, and of an order that is live, but for the
     * asking order's own.
     *
     * @param  list<int>  $codeIds  The codes' row keys.
     * @param  ?ClaimingOrder  $asking  The order whose own claim is left out; null for none.
     * @return list<DiscountRedemption>
     */
    private function counting(array $codeIds, ?ClaimingOrder $asking): array
    {
        $claims = DiscountRedemption::query()->whereIn('discount_code_id', $codeIds)->whereNull('released_at')
            ->orderBy('id')->get(['id', 'discount_code_id', 'person_id', 'order_kind', 'order_reference'])->all();
        $claims = array_values(array_filter($claims, static fn (DiscountRedemption $claim): bool => $claim->order_kind === null || ! $asking?->is(new ClaimingOrder($claim->order_kind, $claim->order_reference))));

        return $this->live($claims);
    }

    /**
     * Of some claims, those whose order is live: every claim that names no kind, and each other as its
     * kind answers.
     *
     * @param  list<DiscountRedemption>  $claims  The claims.
     * @return list<DiscountRedemption> In the same order.
     */
    private function live(array $claims): array
    {
        $references = [];
        foreach ($claims as $claim) {
            if ($claim->order_kind !== null) {
                $references[$claim->order_kind->value][] = $claim->order_reference;
            }
        }
        $live = [];
        foreach ($references as $kind => $ofKind) {
            $live[$kind] = $this->orders->live(ClaimingOrderKind::from($kind), array_values(array_unique($ofKind)));
        }

        return array_values(array_filter($claims, static fn (DiscountRedemption $claim): bool => $claim->order_kind === null
            || in_array($claim->order_reference, $live[$claim->order_kind->value] ?? [], true)));
    }

    /**
     * Release a claim already locked.
     *
     * @param  DiscountRedemption  $claim  The claim, locked and not released.
     */
    private function releaseLocked(DiscountRedemption $claim): void
    {
        $claim->released_at = CarbonImmutable::instance($this->clock->now());
        $claim->save();
    }
}
