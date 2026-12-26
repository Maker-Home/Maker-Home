<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\AffiliationType;
use App\Models\People\Person;
use App\Models\Pricing\DiscountCode;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Pricing\DiscountCodeChange;
use App\Support\Pricing\NewDiscountCode;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * Discount codes (PAY-17): the one place a code is made, changed, found and listed.
 * Who may make or change one is the permission function's; each change is audited.
 *
 * A code is kept in capitals, so a payer may type it in any case, and two codes never differ only by case.
 * What it takes off is fixed when it is made, in the organization's currency where it is an amount; its
 * words, its limits and its end can change, and it can be ended at once, for
 * good. How many times it is used is counted from its claims ({@see DiscountRedemptions}), never stored.
 *
 * A code is made under a named lock on its kept form, taken for the transaction before the check that it
 * is new, so of two requests that make one code at once the second waits and is answered that the code is
 * taken, never an error. The person a code is for is a person who stands: one merged into another is not
 * on file (MEM-14). A code limited to an affiliation type names a type not retired when the
 * type is set, and one that applies by itself, with no code typed, is limited to an affiliation and has no number
 * of uses (MEM-23).
 */
final readonly class DiscountCodes
{
    /** The name of the lock a code is made under, before its kept form. */
    private const string LOCK_PREFIX = 'pricing.discountCode:';

    /** How long a code waits for another request making the same code, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the list.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  NamedLock  $locks  The lock a code is made under.
     * @param  DiscountRedemptions  $redemptions  Counts each code's uses.
     * @param  ClockInterface  $clock  When a code is ended.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private MembershipDays $days,
        private SettingsReader $settings,
        private NamedLock $locks,
        private DiscountRedemptions $redemptions,
        private ClockInterface $clock,
    ) {}

    /**
     * The form a code is kept in: trimmed and in capitals.
     *
     * @param  string  $typed  The code as typed.
     */
    public static function normalized(string $typed): string
    {
        return strtoupper(trim($typed));
    }

    /**
     * Make a code.
     *
     * @param  NewDiscountCode  $code  Its facts.
     * @return DiscountCode|Refusal A refusal: `codeTaken` naming `code` for a code there is already;
     *                              `invalidArgument` naming `amountOff` for an amount of nothing or less, or
     *                              naming `endsOn` for an end before its start; `currencyRefused` naming
     *                              `amountOff` for an amount in another currency.
     *
     * @throws \RuntimeException When another request making the same code holds it past the wait.
     */
    public function create(NewDiscountCode $code): DiscountCode|Refusal
    {
        if ($code->amountOff !== null && $code->amountOff->amount < 1) {
            return StandardRefusals::invalidArgument(['amountOff' => 'A code takes off more than nothing.']);
        }
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        if ($code->amountOff !== null && $code->amountOff->currency !== $currency) {
            return new Refusal(RefusalCode::CurrencyRefused, 'This is not in the currency the organization charges in.', "The amount is in {$code->amountOff->currency}, and the organization charges in {$currency}.", ['amountOff' => "In {$currency}."]);
        }
        $refusal = self::daysRefusal($code->startsOn ?? $this->days->today(), $code->endsOn)
            ?? self::retiredRefusal($code->affiliationType)
            ?? self::byItselfRefusal($code->appliesByItself, $code->affiliationType?->id, $code->usesAllowed, $code->usesPerPerson);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->connections->connection()->transaction(function () use ($code): DiscountCode|Refusal {
            $person = $code->forPerson;
            $kept = self::normalized($code->code);
            if (! $this->locks->acquireForTransaction(self::LOCK_PREFIX.$kept, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
                throw new \RuntimeException('Another request making the same discount code did not finish in time.');
            }
            if (DiscountCode::query()->where('code', $kept)->exists()) {
                return new Refusal(RefusalCode::CodeTaken, 'There is a code like this already. Choose another.', 'A discount code with this text exists, in any case.', ['code' => 'This code is in use already.']);
            }
            $record = new DiscountCode([
                'code' => $kept,
                'words' => $code->words,
                'line_type' => $code->lineType,
                'amount_off' => $code->amountOff?->amount,
                'amount_off_currency' => $code->amountOff?->currency,
                'share_off_millionths' => $code->shareOffMillionths,
                'for_person_id' => $person?->id,
                'uses_allowed' => $code->usesAllowed,
                'uses_per_person' => $code->usesPerPerson,
                'starts_on' => $code->startsOn ?? $this->days->today(),
                'ends_on' => $code->endsOn,
                'affiliation_type_id' => $code->affiliationType?->id,
                'applies_by_itself' => $code->appliesByItself,
            ]);
            $record->save();

            return $record;
        });
    }

    /**
     * Change a code's words and limits: each sent, and nothing else. A change that changes nothing writes
     * nothing.
     *
     * @param  DiscountCode  $code  The code; it is given the stored values after the change.
     * @param  DiscountCodeChange  $change  What changes.
     * @return DiscountCode|Refusal A refusal: `invalidArgument` naming `endsOn` for an end before its start.
     */
    public function change(DiscountCode $code, DiscountCodeChange $change): DiscountCode|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($code, $change): DiscountCode|Refusal {
            $stored = DiscountCode::query()->whereKey($code->id)->lockForUpdate()->firstOrFail();
            if ($change->words !== null) {
                $stored->words = $change->words;
            }
            if ($change->sets('forPersonId')) {
                $stored->for_person_id = $change->forPerson?->id;
            }
            foreach (['usesAllowed' => 'uses_allowed', 'usesPerPerson' => 'uses_per_person', 'startsOn' => 'starts_on', 'endsOn' => 'ends_on'] as $limit => $column) {
                if ($change->sets($limit)) {
                    $stored->setAttribute($column, $change->{$limit});
                }
            }
            if ($change->sets('affiliationTypeId')) {
                $stored->affiliation_type_id = $change->affiliationType?->id;
            }
            if ($change->appliesByItself !== null) {
                $stored->applies_by_itself = $change->appliesByItself;
            }
            $refusal = self::daysRefusal($stored->starts_on, $stored->ends_on)
                ?? ($stored->isDirty('affiliation_type_id') ? self::retiredRefusal($change->affiliationType) : null)
                ?? self::byItselfRefusal($stored->applies_by_itself, $stored->affiliation_type_id, $stored->uses_allowed, $stored->uses_per_person);
            if ($refusal !== null) {
                return $refusal;
            }
            if ($stored->isDirty()) {
                $stored->save();
            }
            $code->setRawAttributes($stored->getAttributes(), true);

            return $code;
        });
    }

    /**
     * End a code at once and for good, as a code that leaked is stopped: no quote or claim takes it from then on,
     * whatever its days say, and the uses claimed stand. An ended code is never begun again, and ending one ended
     * already keeps the moment it was ended.
     *
     * @param  DiscountCode  $code  The code; it is given the stored values after.
     */
    public function end(DiscountCode $code): DiscountCode
    {
        return $this->connections->connection()->transaction(function () use ($code): DiscountCode {
            $stored = DiscountCode::query()->whereKey($code->id)->lockForUpdate()->firstOrFail();
            if ($stored->ended_at === null) {
                $stored->ended_at = CarbonImmutable::instance($this->clock->now());
                $stored->save();
            }
            $code->setRawAttributes($stored->getAttributes(), true);

            return $code;
        });
    }

    /**
     * A code by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?DiscountCode
    {
        return DiscountCode::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of the codes, the newest first.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<DiscountCode>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery();

        /** @var Page<DiscountCode>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Where a code stands in the list of codes (ADM-1): the codes before and after it, its
     * place and the total, as {@see listQuery()} lists them for a page, so nothing is filtered after the
     * rows are read and the read cannot show a code the list would not.
     *
     * @return Neighbors<DiscountCode>
     */
    public function neighbors(DiscountCode $code): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery();

        /** @var Neighbors<DiscountCode> */
        return $this->pager->neighbors($query, $code);
    }

    /**
     * The list of codes, as a page of it and a code's neighbors both read it: every code, ended ones
     * included, the newest first by row key, which holds no null and makes the order total.
     *
     * @return Builder<DiscountCode>
     */
    private function listQuery(): Builder
    {
        return DiscountCode::query()->orderByDesc('id');
    }

    /**
     * How many times each code is used: its claims that count ({@see DiscountRedemptions::uses()}).
     *
     * @param  list<DiscountCode>  $codes  The codes.
     * @return array<int, int> By the codes' row keys.
     */
    public function usesOf(array $codes): array
    {
        return $this->redemptions->uses($codes);
    }

    /**
     * The public id of the one person a code is for; null for anyone.
     */
    public function forPersonPublicId(DiscountCode $code): ?string
    {
        return $this->forPersonPublicIds([$code])[$code->id];
    }

    /**
     * The public id of the one person each of some codes is for, read in one statement for them all.
     *
     * @param  list<DiscountCode>  $codes  The codes.
     * @return array<int, ?string> By the codes' row keys; null for a code for anyone.
     */
    public function forPersonPublicIds(array $codes): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (DiscountCode $code): ?int => $code->for_person_id, $codes), static fn (?int $key): bool => $key !== null)));
        $ids = $keys === [] ? [] : Person::query()->whereKey($keys)->pluck('public_id', 'id')->all();
        $answers = [];
        foreach ($codes as $code) {
            $id = $code->for_person_id === null ? null : $ids[$code->for_person_id] ?? null;
            $answers[$code->id] = is_string($id) ? $id : null;
        }

        return $answers;
    }

    /**
     * The affiliation type a code is limited to; null for anyone.
     */
    public function affiliationTypeOf(DiscountCode $code): ?AffiliationType
    {
        return $this->affiliationTypesOf([$code])[$code->id];
    }

    /**
     * The affiliation type each of some codes is limited to, read in one statement for them all.
     *
     * @param  list<DiscountCode>  $codes  The codes.
     * @return array<int, ?AffiliationType> By the codes' row keys; null for a code for anyone.
     */
    public function affiliationTypesOf(array $codes): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (DiscountCode $code): ?int => $code->affiliation_type_id, $codes), static fn (?int $key): bool => $key !== null)));
        /** @var array<int, AffiliationType> $types */
        $types = $keys === [] ? [] : AffiliationType::query()->whereKey($keys)->get()->keyBy('id')->all();
        $answers = [];
        foreach ($codes as $code) {
            $answers[$code->id] = $code->affiliation_type_id === null ? null : $types[$code->affiliation_type_id] ?? null;
        }

        return $answers;
    }

    /**
     * The refusal of a retired affiliation type, offered to no new discount, as a type unknown is refused.
     *
     * @param  ?AffiliationType  $type  The type; null for none.
     */
    private static function retiredRefusal(?AffiliationType $type): ?Refusal
    {
        return $type?->retired_at === null ? null
            : new Refusal(RefusalCode::UnknownReference, 'Choose an affiliation type from the list.', 'The affiliation type is retired, and is offered to no new discount.', ['affiliationTypeId' => 'Choose an affiliation type from the list.']);
    }

    /**
     * The refusal of a code that applies by itself without what that asks: an affiliation type whose holders
     * alone it applies to, and no number of uses, since nothing is typed and nothing is claimed.
     *
     * @param  bool  $byItself  Whether it applies by itself.
     * @param  ?int  $affiliationTypeKey  The affiliation type's row key; null for none.
     * @param  ?int  $usesAllowed  Its uses in all; null for no limit.
     * @param  ?int  $usesPerPerson  Its uses for one person; null for no limit.
     */
    private static function byItselfRefusal(bool $byItself, ?int $affiliationTypeKey, ?int $usesAllowed, ?int $usesPerPerson): ?Refusal
    {
        if (! $byItself) {
            return null;
        }
        if ($affiliationTypeKey === null) {
            return StandardRefusals::invalidArgument(['appliesByItself' => 'A discount that applies by itself is limited to an affiliation.']);
        }

        return $usesAllowed === null && $usesPerPerson === null ? null : StandardRefusals::invalidArgument(['appliesByItself' => 'A discount that applies by itself has no number of uses.']);
    }

    /**
     * The refusal of an end before the start, if it is one.
     *
     * @param  string  $startsOn  The first day, `Y-m-d`.
     * @param  ?string  $endsOn  The last day, `Y-m-d`; null for no end.
     */
    private static function daysRefusal(string $startsOn, ?string $endsOn): ?Refusal
    {
        return $endsOn !== null && $endsOn < $startsOn ? StandardRefusals::invalidArgument(['endsOn' => 'A code ends on or after the day it starts.']) : null;
    }
}
