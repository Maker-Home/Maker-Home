<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Pricing\ClaimingOrderType;
use App\Models\People\Person;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\DiscountRedemption;
use App\Services\People\Affiliations;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\People\PersonMerge;
use App\Support\Pricing\ClaimingOrder;
use App\Support\Pricing\ClaimingOrders;
use App\Support\Pricing\QuoteFacts;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The uses of discount codes (PAY-17): whether a code may be used
 * by a payer on a day, its use claimed by an order, and a claim released where that order is dropped or
 * fails, or by an admin. It is the one judge of a code's limits and of what counts as a use, for the
 * price rule, the claim and the count a code is answered with alike.
 *
 * A claim names its order by type and reference ({@see ClaimingOrder}). It counts as a use while it is not
 * released and its order is live, as the part that makes orders of the type answers ({@see ClaimingOrders});
 * a claim written before claims named their type always counts. So the claim of an order that never ended
 * stops holding its use when the order is dead, without a sweep, and a use is never given twice while the
 * order may still be charged: an order answered not live is never live again.
 *
 * What an order is owed by a claim it made is decided once, by {@see self::heldClaim()}, which the price
 * and the claim both read, so they never disagree. A claim that stands, its order live, holds its use
 * whatever changed since: a limit lowered below the uses claimed or the code ended leaves it, and claiming
 * first and pricing after answers the price the claim was made at. An order whose claim was released, or
 * whose order is dead, has had its use and is refused the code. Only an order that has made no
 * claim is judged afresh, by the code's limits.
 *
 * A claim is made in the transaction that orders the charge, under a lock on the code's row, so of two
 * orders that claim a code's last use one is refused when it is ordered, and the charge is never made at
 * a price the code has stopped giving. One order claims a code once: the same claim made again answers the
 * claim it made, so a repeated order uses the code once. A released claim is no use; nothing is deleted.
 *
 * Whatever makes a code unusable, the answer is the one refusal `codeRefused`, with the same words, so a
 * stranger guessing codes learns nothing from the answer of which exist. The reads made do differ: a
 * code's claims are counted only where it sets a limit, in the database, and the type is asked about them
 * only where the count reaches the limit. What bounds guessing is the operation that takes a code from the
 * public, which counts each refused one as a wrong guess.
 *
 * It is also the part's holder of references to people, for a merge: the person a code is for and the
 * payer of a claim move to the person kept (MEM-14).
 */
final readonly class DiscountRedemptions implements PersonReferenceHolder
{
    /** The most standing claims a code is answered with, the newest first. */
    public const int CLAIMS_SHOWN = 200;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a claim must be made in. Its default connection is asked at each call.
     * @param  ClockInterface  $clock  When a claim is released.
     * @param  PersonRepository  $people  Finds a payer who stands.
     * @param  ClaimingOrders  $orders  Whether each claim's order is live.
     * @param  CursorPager  $pager  Pages a code's claims.
     * @param  Affiliations  $affiliations  Who holds an affiliation on a day, for a code limited to an affiliation.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private PersonRepository $people,
        private ClaimingOrders $orders,
        private CursorPager $pager,
        private Affiliations $affiliations,
    ) {}

    /**
     * A code by what a payer typed, or null.
     *
     * @param  string  $typed  The code as typed, in any case.
     * @param  ?QuoteFacts  $facts  Where a caller pricing many requests at once keeps a code once read; null for none.
     */
    public function findByCode(string $typed, ?QuoteFacts $facts = null): ?DiscountCode
    {
        $text = DiscountCodes::normalized($typed);
        $read = static fn (): ?DiscountCode => DiscountCode::query()->where('code', $text)->first();

        return $facts === null ? $read() : $facts->codeByText($text, $read);
    }

    /**
     * A code by its row key, or null.
     *
     * @param  int  $key  The row key.
     * @param  ?QuoteFacts  $facts  Where a caller pricing many requests at once keeps a code once read; null for none.
     */
    public function byKey(int $key, ?QuoteFacts $facts = null): ?DiscountCode
    {
        $read = static fn (): ?DiscountCode => DiscountCode::query()->whereKey($key)->first();

        return $facts === null ? $read() : $facts->codeByKey($key, $read);
    }

    /**
     * Whether the code an order keeps can still be used by its payer on a day, as {@see usable()} answers
     * the order. Asked to lock, it reads the code's row under the lock a claim takes, inside the caller's
     * transaction, so a use another order claims at that moment is counted, and none is claimed until the
     * caller's transaction ends.
     *
     * @param  int  $codeKey  The row key of the code the order keeps; one not on record holds for nobody.
     * @param  ?Person  $payer  Who would pay; null for a payer not on record.
     * @param  string  $day  The day, `Y-m-d`.
     * @param  ClaimingOrder  $order  The order that keeps it.
     * @param  bool  $lock  Whether to lock the code's row.
     * @param  ?list<int>  $holders  The row keys of the people the order's lines are for, of whom one must hold the
     *                               code's affiliation where it is limited to an affiliation; null where they are not known.
     * @param  ?QuoteFacts  $facts  Where a caller reading many orders at once keeps a code once read, which a read
     *                              under the lock never takes; null for none.
     *
     * @throws \LogicException When asked to lock outside a transaction.
     */
    public function stillHolds(int $codeKey, ?Person $payer, string $day, ClaimingOrder $order, bool $lock, ?array $holders = null, ?QuoteFacts $facts = null): bool
    {
        if (! $lock) {
            return $this->usable($this->byKey($codeKey, $facts), $payer, $day, $order, $holders);
        }
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A discount code is locked inside the transaction that relies on it.');
        }

        return $this->usable(DiscountCode::query()->whereKey($codeKey)->lockForUpdate()->first(), $payer, $day, $order, $holders);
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
     * Whether a code may be used by a payer on a day. An order that asks is owed what its own claim holds
     * ({@see self::heldClaim()}); one that has made none, or no order, is judged afresh: the code exists and
     * was not ended, the day is within its days, it is for anyone or for this payer, it has uses left in
     * all, and this payer has uses of it left. A payer not on record may use a code for anyone; their own
     * uses are counted when the charge is ordered. A code limited to an affiliation is usable only
     * where one of the people the lines are for holds it on the day ({@see Affiliations::heldOn()}); where they
     * are not known yet, as before a call is priced, that is judged when it is priced, and a code no line's
     * person holds is refused there in the same words.
     *
     * @param  ?DiscountCode  $code  The code; null for one that does not exist, which is never usable.
     * @param  ?Person  $payer  Who would pay; null for a payer not on record.
     * @param  string  $day  The day, `Y-m-d`.
     * @param  ?ClaimingOrder  $asking  The order that asks; null for none.
     * @param  ?list<int>  $holders  The row keys of the people the lines are for; null where they are not known.
     */
    public function usable(?DiscountCode $code, ?Person $payer, string $day, ?ClaimingOrder $asking = null, ?array $holders = null): bool
    {
        if ($code === null) {
            return false;
        }
        if ($code->affiliation_type_id !== null && $holders !== null && $this->affiliations->holdersOf($holders, $code->affiliation_type_id, $day) === []) {
            return false;
        }
        $held = $asking === null ? null : $this->heldClaim($code, $asking);
        if ($held !== null) {
            return ! $held instanceof Refusal;
        }

        return $code->ended_at === null
            && $day >= $code->starts_on
            && ($code->ends_on === null || $day <= $code->ends_on)
            && ($code->for_person_id === null || $code->for_person_id === $payer?->id)
            && ($code->uses_allowed === null || ! $this->usedUp($code, null, $code->uses_allowed))
            && ($code->uses_per_person === null || $payer === null || ! $this->usedUp($code, $payer, $code->uses_per_person));
    }

    /**
     * The discounts that apply by themselves on a day, with no code typed (PAY-17, MEM-23): not ended, the day
     * within their days, the oldest first. Whether each is for the payer, and which lines' people are
     * holders of the affiliation it is limited to, is judged by the price rule.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  ?QuoteFacts  $facts  Where a caller pricing many requests at once keeps them once read; null for none.
     * @return list<DiscountCode>
     */
    public function applyingByThemselves(string $day, ?QuoteFacts $facts = null): array
    {
        $read = static fn (): array => array_values(DiscountCode::query()->where('applies_by_itself', true)->whereNull('ended_at')
            ->where('starts_on', '<=', $day)->where(static function (Builder $query) use ($day): void {
                $query->whereNull('ends_on')->orWhere('ends_on', '>=', $day);
            })->orderBy('id')->get()->all());

        return $facts === null ? $read() : $facts->applyingByThemselves($day, $read);
    }

    /**
     * The row keys of the people some lines are for, by the lines' positions: a line names its person where
     * that is not the payer, and is otherwise the payer's. Read in one query; a person not on record, or
     * merged into another, is null, and holds nothing.
     *
     * @param  array<int, ?string>  $publicIds  Each line's person's public id, by position; null for nobody on record.
     * @return array<int, ?int> By position.
     */
    public function holderKeys(array $publicIds): array
    {
        $wanted = array_values(array_unique(array_filter($publicIds, static fn (?string $id): bool => $id !== null)));
        $keys = $wanted === [] ? [] : Person::query()->whereIn('public_id', $wanted)->whereNull('merged_into_person_id')->pluck('id', 'public_id')->all();

        return array_map(static fn (?string $id): ?int => $id === null || ! isset($keys[$id]) ? null : (int) $keys[$id], $publicIds);
    }

    /**
     * Of some lines' people, those who hold the affiliation a code is limited to on a day, by the lines' positions;
     * every line's person where the code is for anyone.
     *
     * @param  array<int, ?int>  $holders  Each line's person's row key, by position; null for nobody on record.
     * @param  string  $day  The day, `Y-m-d`.
     * @return array<int, bool> By position.
     */
    public function holding(DiscountCode $code, array $holders, string $day): array
    {
        if ($code->affiliation_type_id === null) {
            return array_map(static fn (?int $key): bool => true, $holders);
        }
        $holding = $this->affiliations->holdersOf(array_values(array_filter($holders, static fn (?int $key): bool => $key !== null)), $code->affiliation_type_id, $day);

        return array_map(static fn (?int $key): bool => $key !== null && in_array($key, $holding, true), $holders);
    }

    /**
     * Whether a typed code is a guess, the one rule of every operation that takes a code for what it
     * records as a refused credential: a code that does not exist, or that the payer may not use on the
     * day (ended, outside its days, another person's, or used up), judged before the call is priced. A
     * real code the payer may use that is refused later, for taking nothing off the call or for a last use
     * another call took meanwhile, is no guess.
     *
     * @param  string  $typed  The code as typed, in any case.
     * @param  ?Person  $payer  Who would pay; null for a payer not on record.
     * @param  string  $day  The day, `Y-m-d`.
     * @param  ?ClaimingOrder  $asking  The order that asks; null for none.
     */
    public function isGuess(string $typed, ?Person $payer, string $day, ?ClaimingOrder $asking = null): bool
    {
        return ! $this->usable($this->findByCode($typed), $payer, $day, $asking);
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
        foreach ($this->counting(array_keys($uses)) as $claim) {
            $uses[$claim->discount_code_id]++;
        }

        return $uses;
    }

    /**
     * A code's claims not released, the newest first, at most {@see self::CLAIMS_SHOWN}, each with whether
     * it counts as a use: one whose order is dead does not. Every claim, past the newest, is
     * paged by {@see self::claimsPage()}.
     *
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
     * One page of a code's claims, released ones included, the newest first, each with whether it counts as
     * a use now; or only one order's. A cursor this list did not give is refused with code `invalidArgument`.
     *
     * @param  ?string  $orderReference  The reference of the one order whose claims are wanted, of any
     *                                   type; null for every claim.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<array{claim: DiscountRedemption, counts: bool}>|Refusal
     */
    public function claimsPage(DiscountCode $code, ?string $orderReference, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = DiscountRedemption::query()->where('discount_code_id', $code->id)->orderByDesc('id');
        if ($orderReference !== null) {
            $query->where('order_reference', $orderReference);
        }
        $read = $this->pager->page($query, $page);
        if ($read instanceof Refusal) {
            return $read;
        }
        /** @var list<DiscountRedemption> $claims */
        $claims = $read->items;
        $counting = array_map(static fn (DiscountRedemption $claim): int => $claim->id, $this->live(array_values(array_filter($claims, static fn (DiscountRedemption $claim): bool => $claim->released_at === null))));

        return $read->withItems(array_map(static fn (DiscountRedemption $claim): array => ['claim' => $claim, 'counts' => in_array($claim->id, $counting, true)], $claims));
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
     *
     * @param  list<DiscountRedemption>  $claims  The claims.
     * @return array<int, array{payer: ?string, code: string}> By the claims' row keys; the payer null for a
     *                                                         purchase's buyer not on record.
     */
    public function publicIdsOf(array $claims): array
    {
        $people = Person::query()->whereIn('id', array_values(array_filter(array_map(static fn (DiscountRedemption $claim): ?int => $claim->person_id, $claims), static fn (?int $id): bool => $id !== null)))->pluck('public_id', 'id')->all();
        $codes = DiscountCode::query()->whereIn('id', array_map(static fn (DiscountRedemption $claim): int => $claim->discount_code_id, $claims))->pluck('public_id', 'id')->all();
        $ids = [];
        foreach ($claims as $claim) {
            $ids[$claim->id] = ['payer' => $claim->person_id === null ? null : (string) $people[$claim->person_id], 'code' => (string) $codes[$claim->discount_code_id]];
        }

        return $ids;
    }

    /**
     * Claim one use of a code for an order, in the transaction that orders it. The same order claiming the
     * same code again is answered the claim it made while it counts. An order of a type that claims again
     * whose claim has stopped counting, or was released, is judged afresh, and where a use is left its claim
     * counts once more.
     *
     * @param  string  $typed  The code as the payer typed it.
     * @param  ?Person  $payer  Who pays; null for a buyer not on record, who is given the code only where
     *                          it is for anyone, and whose claim is given its payer later ({@see givePayer()}).
     * @param  ClaimingOrder  $order  The order, by its type and its own reference.
     * @param  string  $day  The day the price was worked out for, `Y-m-d`.
     * @return DiscountRedemption|Refusal A refusal with code `codeRefused` where the code is unknown, ended,
     *                                    outside its days, not for this payer or used up, or where this order
     *                                    claimed it and the claim was released or the order is
     *                                    dead.
     *
     * @throws \LogicException When no transaction is open: a claim stands or falls with its order.
     */
    public function claim(string $typed, ?Person $payer, ClaimingOrder $order, string $day): DiscountRedemption|Refusal
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A discount code is claimed in the transaction that orders the charge.');
        }
        $code = DiscountCode::query()->where('code', DiscountCodes::normalized($typed))->lockForUpdate()->first();
        if ($code === null) {
            return self::refused();
        }
        $held = $this->heldClaim($code, $order);
        if ($held !== null) {
            return $held;
        }
        if (! $this->usable($code, $payer, $day)) {
            return self::refused();
        }
        // An order that claims again makes its own claim a use once more; any other order has none yet.
        $claim = $this->claimOf($code, $order) ?? new DiscountRedemption(['discount_code_id' => $code->id, 'order_type' => $order->type, 'order_reference' => $order->reference]);
        $claim->person_id ??= $payer?->id;
        $claim->released_at = null;
        $claim->save();

        return $claim;
    }

    /**
     * Release every claim an order made, where the order was dropped or failed, so each use is free again.
     * A claim released already is left as it is.
     *
     * @param  ClaimingOrder  $order  The order, by its type and its own reference.
     * @return int How many claims were released now.
     *
     * @throws \LogicException When no transaction is open: a release stands or falls with the order's end.
     */
    public function release(ClaimingOrder $order): int
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A claim is released in the transaction that records its order\'s end.');
        }
        $released = 0;
        $claims = DiscountRedemption::query()->where('order_type', $order->type->value)->where('order_reference', $order->reference)
            ->whereNull('released_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($claims as $claim) {
            $this->releaseLocked($claim);
            $released++;
        }

        return $released;
    }

    /**
     * Release the claims an order made of every code but one, as a purchase whose code was changed or
     * cleared after an earlier charge failed frees what that charge claimed, in the transaction that orders
     * its next charge. A claim released already is left as it is.
     *
     * @param  ?int  $keptCodeId  The row key of the code whose claim is kept; null to release every claim.
     * @return int How many claims were released now.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function releaseOthers(ClaimingOrder $order, ?int $keptCodeId): int
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A claim is released in the transaction that orders its order\'s charge.');
        }
        $query = DiscountRedemption::query()->where('order_type', $order->type->value)->where('order_reference', $order->reference)->whereNull('released_at');
        if ($keptCodeId !== null) {
            $query->where('discount_code_id', '!=', $keptCodeId);
        }
        $released = 0;
        foreach ($query->orderBy('id')->lockForUpdate()->get() as $claim) {
            $this->releaseLocked($claim);
            $released++;
        }

        return $released;
    }

    /**
     * Give each claim an order made with no payer its payer, once the order puts them on record: in the
     * transaction that completes a purchase whose buyer was not on record.
     *
     * @param  Person  $payer  Who paid.
     * @return int How many claims were given their payer.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function givePayer(ClaimingOrder $order, Person $payer): int
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A claim is given its payer in the transaction that completes its order.');
        }
        $given = 0;
        foreach (DiscountRedemption::query()->where('order_type', $order->type->value)->where('order_reference', $order->reference)->whereNull('person_id')->orderBy('id')->lockForUpdate()->get() as $claim) {
            $claim->person_id = $payer->id;
            $claim->save();
            $given++;
        }

        return $given;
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
        if ($this->connections->connection()->transactionLevel() === 0) {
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
     */
    #[\Override]
    public function checkMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the person a code is for, and the payer of each claim, to the person kept.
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
     * What an order is owed by the claim it made of a code: the one decision the price and the claim both
     * read. A claim not released whose order is live holds its use, whatever changed since; a claim
     * released, or one whose order is dead, leaves the order no use of the code, unless its type
     * claims again ({@see ClaimingOrders::claimsAgain()}), when the order is judged afresh.
     *
     * @return DiscountRedemption|Refusal|null The claim it holds; the refusal `codeRefused` where it has had its
     *                                         use; null where it has made no claim of the code, or where its
     *                                         type claims again and its claim does not count now.
     */
    private function heldClaim(DiscountCode $code, ClaimingOrder $order): DiscountRedemption|Refusal|null
    {
        $claimed = $this->claimOf($code, $order);
        if ($claimed === null) {
            return null;
        }
        if ($claimed->released_at === null && $this->live([$claimed]) !== []) {
            return $claimed;
        }

        // An order of a type that claims again is judged afresh, as one that has made no claim.
        return $this->orders->claimsAgain($order->type) ? null : self::refused();
    }

    /**
     * The one claim an order made of a code, whether it counts or not; null for none.
     */
    private function claimOf(DiscountCode $code, ClaimingOrder $order): ?DiscountRedemption
    {
        return DiscountRedemption::query()->where('discount_code_id', $code->id)
            ->where('order_type', $order->type->value)->where('order_reference', $order->reference)->first();
    }

    /**
     * Whether a code's claims that count, or one payer's of them, reach a limit. They are counted in the
     * database, and the types are asked about them only where the count of those not released reaches the
     * limit, since otherwise no answer can tip it.
     *
     * @param  ?Person  $payer  The payer whose claims are counted; null for every claim.
     */
    private function usedUp(DiscountCode $code, ?Person $payer, int $limit): bool
    {
        $query = DiscountRedemption::query()->where('discount_code_id', $code->id)->whereNull('released_at');
        if ($payer !== null) {
            $query->where('person_id', $payer->id);
        }
        if ($query->clone()->count() < $limit) {
            return false;
        }

        return count($this->live(array_values($query->orderBy('id')->get(['id', 'order_type', 'order_reference'])->all()))) >= $limit;
    }

    /**
     * The claims of some codes that count as uses: not released, and of an order that is live.
     *
     * @param  list<int>  $codeIds  The codes' row keys.
     * @return list<DiscountRedemption>
     */
    private function counting(array $codeIds): array
    {
        return $this->live(array_values(DiscountRedemption::query()->whereIn('discount_code_id', $codeIds)->whereNull('released_at')
            ->orderBy('id')->get(['id', 'discount_code_id', 'person_id', 'order_type', 'order_reference'])->all()));
    }

    /**
     * Of some claims, those whose order is live: every claim that names no type, and each other as its
     * type answers.
     *
     * @param  list<DiscountRedemption>  $claims  The claims.
     * @return list<DiscountRedemption> In the same order.
     */
    private function live(array $claims): array
    {
        $references = [];
        foreach ($claims as $claim) {
            if ($claim->order_type !== null) {
                $references[$claim->order_type->value][] = $claim->order_reference;
            }
        }
        $live = [];
        foreach ($references as $type => $ofType) {
            $live[$type] = $this->orders->live(ClaimingOrderType::from($type), array_values(array_unique($ofType)));
        }

        return array_values(array_filter($claims, static fn (DiscountRedemption $claim): bool => $claim->order_type === null
            || in_array($claim->order_reference, $live[$claim->order_type->value] ?? [], true)));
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
