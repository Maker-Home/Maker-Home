<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\DiscountRedemption;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Pricing\DiscountCodeChange;
use App\Support\Pricing\NewDiscountCode;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Discount codes (docs/design.md PAY-17, R187): the one place a code is made, changed, found and listed.
 * Who may make or change one is the permission function's; each change is audited.
 *
 * A code is kept in capitals, so a payer may type it in any case, and two codes never differ only by case.
 * What it takes off is fixed when it is made, in the organization's currency where it is an amount (the
 * plan's decision 3); its words, its limits and its end can change. How many times it is used is counted
 * from its claims ({@see DiscountRedemptions}), never stored.
 */
final readonly class DiscountCodes
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the list.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  SettingsReader  $settings  The organization's currency.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private MembershipDays $days,
        private SettingsReader $settings,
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
     * @return DiscountCode|Refusal A refusal: `malformed` naming `code` for a code in use already, naming
     *                              `amountOff` for an amount of nothing or less, or naming `endsOn` for an
     *                              end before its start; `currencyRefused` naming `amountOff`
     *                              for an amount in another currency; `unknownReference` naming
     *                              `forPersonId` for a person not on file.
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

        return $this->database->transaction(function () use ($code): DiscountCode|Refusal {
            $person = null;
            if ($code->forPersonId !== null) {
                $person = $this->person($code->forPersonId);
                if ($person === null) {
                    return self::unknownPerson();
                }
            }
            $kept = self::normalized($code->code);
            if (DiscountCode::query()->where('code', $kept)->exists()) {
                return StandardRefusals::malformed(['code' => 'This code is in use already.']);
            }
            $record = new DiscountCode([
                'code' => $kept,
                'words' => $code->words,
                'line_kind' => $code->lineKind,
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
     * Change a code's words and limits: each sent, and nothing else. A change that changes nothing writes
     * nothing.
     *
     * @param  DiscountCode  $code  The code; it is given the stored values after the change.
     * @param  DiscountCodeChange  $change  What changes.
     * @return DiscountCode|Refusal A refusal: `malformed` naming `endsOn` for an end before its start;
     *                              `unknownReference` naming `forPersonId` for a person not on file.
     */
    public function change(DiscountCode $code, DiscountCodeChange $change): DiscountCode|Refusal
    {
        return $this->database->transaction(function () use ($code, $change): DiscountCode|Refusal {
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
        $query = DiscountCode::query()->orderByDesc('id');

        /** @var Page<DiscountCode>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * How many times each code is used: its claims not released.
     *
     * @param  list<DiscountCode>  $codes  The codes.
     * @return array<int, int> By the codes' row keys.
     */
    public function usesOf(array $codes): array
    {
        $uses = [];
        foreach ($codes as $code) {
            $uses[$code->id] = 0;
        }
        if ($uses === []) {
            return [];
        }
        $counted = DiscountRedemption::query()->whereIn('discount_code_id', array_keys($uses))->whereNull('released_at')
            ->selectRaw('discount_code_id, count(*) as uses')->groupBy('discount_code_id')->get();
        foreach ($counted as $row) {
            $uses[(int) $row->getAttribute('discount_code_id')] = (int) $row->getAttribute('uses');
        }

        return $uses;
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
     * A person by their public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    private function person(string $publicId): ?Person
    {
        return Person::query()->where('public_id', $publicId)->first();
    }

    /**
     * The refusal of a person not on file.
     */
    private static function unknownPerson(): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'There is nobody on file with that id.', 'forPersonId names no person.', ['forPersonId' => 'Nobody on file has this id.']);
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
