<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\NamedLock;
use App\Contracts\People\PersonRecords;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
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
 * Discount codes (docs/design.md PAY-17, R187): the one place a code is made, changed, found and listed.
 * Who may make or change one is the permission function's; each change is audited.
 *
 * A code is kept in capitals, so a payer may type it in any case, and two codes never differ only by case.
 * What it takes off is fixed when it is made, in the organization's currency where it is an amount (the
 * plan's decision 3); its words, its limits and its end can change, and it can be ended at once, for
 * good. How many times it is used is counted from its claims ({@see DiscountRedemptions}), never stored.
 *
 * A code is made under a named lock on its kept form, taken for the transaction before the check that it
 * is new, so of two requests that make one code at once the second waits and is answered that the code is
 * taken, never an error. The person a code is for is a person who stands: one merged into another is not
 * on file (MEM-14).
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
     * @param  PersonRecords  $people  Finds a person who stands.
     * @param  DiscountRedemptions  $redemptions  Counts each code's uses.
     * @param  ClockInterface  $clock  When a code is ended.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private MembershipDays $days,
        private SettingsReader $settings,
        private NamedLock $locks,
        private PersonRecords $people,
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
     *                              `malformed` naming `amountOff` for an amount of nothing or less, or
     *                              naming `endsOn` for an end before its start; `currencyRefused` naming
     *                              `amountOff` for an amount in another currency; `unknownReference` naming
     *                              `forPersonId` for a person not on file.
     *
     * @throws \RuntimeException When another request making the same code holds it past the wait.
     */
    public function create(NewDiscountCode $code): DiscountCode|Refusal
    {
        if ($code->amountOff !== null && $code->amountOff->amount < 1) {
            return StandardRefusals::malformed(['amountOff' => 'A code takes off more than nothing.']);
        }
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        if ($code->amountOff !== null && $code->amountOff->currency !== $currency) {
            return new Refusal(RefusalCode::CurrencyRefused, 'This is not in the currency the organization charges in.', "The amount is in {$code->amountOff->currency}, and the organization charges in {$currency}.", ['amountOff' => "In {$currency}."]);
        }
        $refusal = self::daysRefusal($code->startsOn ?? $this->days->today(), $code->endsOn);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->connections->connection()->transaction(function () use ($code): DiscountCode|Refusal {
            $person = null;
            if ($code->forPersonId !== null) {
                $person = $this->person($code->forPersonId);
                if ($person === null) {
                    return self::unknownPerson();
                }
            }
            $kept = self::normalized($code->code);
            if (! $this->locks->takeForTransaction(self::LOCK_PREFIX.$kept, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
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
            ]);
            $record->save();

            return $record;
        });
    }

    /**
     * Change a code's words and limits: each sent, and nothing else; and end it at once where asked, for
     * good. A change that changes nothing writes nothing, and ending a code ended already keeps the moment
     * it was ended.
     *
     * @param  DiscountCode  $code  The code; it is given the stored values after the change.
     * @param  DiscountCodeChange  $change  What changes.
     * @return DiscountCode|Refusal A refusal: `malformed` naming `endsOn` for an end before its start;
     *                              `unknownReference` naming `forPersonId` for a person not on file.
     */
    public function change(DiscountCode $code, DiscountCodeChange $change): DiscountCode|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($code, $change): DiscountCode|Refusal {
            $stored = DiscountCode::query()->whereKey($code->id)->lockForUpdate()->firstOrFail();
            if ($change->words !== null) {
                $stored->words = $change->words;
            }
            if ($change->sets('forPersonId')) {
                $person = null;
                if ($change->forPersonId !== null) {
                    $person = $this->person($change->forPersonId);
                    if ($person === null) {
                        return self::unknownPerson();
                    }
                }
                $stored->for_person_id = $person?->id;
            }
            foreach (['usesAllowed' => 'uses_allowed', 'usesPerPerson' => 'uses_per_person', 'startsOn' => 'starts_on', 'endsOn' => 'ends_on'] as $limit => $column) {
                if ($change->sets($limit)) {
                    $stored->setAttribute($column, $change->{$limit});
                }
            }
            $refusal = self::daysRefusal($stored->starts_on, $stored->ends_on);
            if ($refusal !== null) {
                return $refusal;
            }
            if ($change->endsNow && $stored->ended_at === null) {
                $stored->ended_at = CarbonImmutable::instance($this->clock->now());
            }
            if ($stored->isDirty()) {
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
     * @return Page<DiscountCode>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery();

        /** @var Page<DiscountCode>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Where a code stands in the list of codes (docs/design.md ADM-1): the codes before and after it, its
     * place and the total, as {@see listQuery()} lists them for a page, so nothing is filtered after the
     * rows are read and the read cannot show a code the list would not.
     *
     * @param  DiscountCode  $code  The code.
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
     *
     * @param  DiscountCode  $code  The code.
     */
    public function forPersonPublicId(DiscountCode $code): ?string
    {
        return $code->for_person_id === null ? null : Person::query()->whereKey($code->for_person_id)->value('public_id');
    }

    /**
     * A person who stands, by their public id: null also for one merged into another.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    private function person(string $publicId): ?Person
    {
        return $this->people->find($publicId);
    }

    /**
     * The refusal of a person not on file.
     */
    private static function unknownPerson(): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'No person was found with that id.', 'forPersonId names no person.', ['forPersonId' => 'No person was found with this id.']);
    }

    /**
     * The refusal of an end before the start, if it is one.
     *
     * @param  string  $startsOn  The first day, `Y-m-d`.
     * @param  ?string  $endsOn  The last day, `Y-m-d`; null for no end.
     */
    private static function daysRefusal(string $startsOn, ?string $endsOn): ?Refusal
    {
        return $endsOn !== null && $endsOn < $startsOn ? StandardRefusals::malformed(['endsOn' => 'A code ends on or after the day it starts.']) : null;
    }
}
