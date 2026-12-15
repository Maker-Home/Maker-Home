<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Enums\Catalogue\RefusalCode;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SessionPurchase;
use App\Models\Registrations\SessionPurchaseSeat;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Models\Sessions\PricingLevel;
use App\Support\Api\StandardRefusals;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\SessionDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * The pricing levels of programs, and the copies a session over or canceled keeps of its program's
 * (docs/design.md EVT-43, EVT-5, EVT-1): the one reader and the one writer of them. A record's levels are given whole: a level named by its id is kept and changed, one
 * with no id is new, and one of the record left out is retired, never deleted, since a registration names
 * it. A retired level named again is offered again. The levels sent stand in the order sent. A record
 * always keeps one level not retired, since the list sent holds one at least. The tax class a level's lines
 * are set apart in is the tax table's to set, so a level kept keeps its own, and a new one takes what a copy
 * carries or none.
 */
final readonly class PricingLevels
{
    /** The most levels one program or session offers. */
    public const int MOST = 8;

    /** The field a refusal names. */
    public const string FIELD = 'pricingLevels';

    /**
     * @param  ConnectionResolverInterface  $connections  Whether a write is inside a transaction. Its default connection is asked at each call.
     * @param  ClockInterface  $clock  The moment a level is retired.
     */
    public function __construct(private ConnectionResolverInterface $connections, private ClockInterface $clock) {}

    /**
     * The levels of some programs, those offered first in their order, then the retired.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, list<PricingLevelDetails>> By the programs' row keys, every program given among them.
     */
    public function ofPrograms(array $programKeys): array
    {
        return $this->of('program_id', $programKeys);
    }

    /**
     * The levels some sessions recorded once over or canceled, those offered first in their order, then the
     * retired.
     *
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return array<int, list<PricingLevelDetails>> By the sessions' row keys, every session given among them.
     */
    public function ofSessions(array $sessionKeys): array
    {
        return $this->of('session_id', $sessionKeys);
    }

    /**
     * Some levels by their row keys, retired or not.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, PricingLevelDetails> By row key; a key of no level is left out.
     */
    public function byKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $levels = [];
        foreach (PricingLevel::query()->whereIn('id', array_values(array_unique($keys)))->get() as $row) {
            $levels[$row->id] = self::getDetails($row);
        }

        return $levels;
    }

    /**
     * The refusal of a list of levels as sent, before anything is read: a price in another currency than
     * the organization's, a level with no name where there are several, a name or an id given twice.
     *
     * @param  list<PricingLevelInput>  $levels  The levels sent, one or more.
     * @param  string  $currency  The organization's currency.
     * @return ?Refusal `currencyRefused` or `invalidArgument`, naming the level's field; null where the list may stand.
     */
    public static function refusal(array $levels, string $currency): ?Refusal
    {
        $names = [];
        $ids = [];
        foreach ($levels as $place => $level) {
            $field = self::FIELD.'.'.$place;
            foreach (['memberPrice' => $level->memberPrice, 'nonmemberPrice' => $level->nonmemberPrice, 'materialsFee' => $level->materialsFee] as $name => $price) {
                if ($price !== null && $price->currency !== $currency) {
                    return new Refusal(RefusalCode::CurrencyRefused, "Prices here are in {$currency}.", "{$field}.{$name} is in {$price->currency}; the organization charges in {$currency}.", ["{$field}.{$name}" => "Prices here are in {$currency}."]);
                }
            }
            $name = $level->name === null ? '' : mb_strtolower(trim($level->name));
            if ($name === '' && count($levels) > 1) {
                return StandardRefusals::invalidArgument(["{$field}.name" => 'Each option needs a name where there are several.'], 'A pricing level has no name, and the record has several.');
            }
            if ($name !== '' && isset($names[$name])) {
                return StandardRefusals::invalidArgument(["{$field}.name" => 'Two options have this name.'], 'Two pricing levels have the same name.');
            }
            $names[$name] = true;
            if ($level->id !== null) {
                if (isset($ids[$level->id])) {
                    return StandardRefusals::invalidArgument(["{$field}.id" => 'This option is sent twice.'], 'Two pricing levels name the same id.');
                }
                $ids[$level->id] = true;
            }
        }

        return null;
    }

    /**
     * The refusal of a program that would limit its seats both by its own number and by
     * numbers on its levels, which is never both (EVT-43, EVT-6).
     *
     * @param  ?int  $seats  Its own number, as it would stand; null for none.
     * @param  list<PricingLevelInput|PricingLevelDetails>  $levels  Its levels offered, as they would stand.
     * @return ?Refusal `invalidArgument` naming `seats`; null where it limits them one way or not at all.
     */
    public static function bothLimitsRefusal(?int $seats, array $levels): ?Refusal
    {
        if ($seats === null || ! SessionDetails::limitedByLevels($levels)) {
            return null;
        }
        $words = 'You can\'t limit the seats both here and on the options. Clear the seats, or each option\'s number.';

        return StandardRefusals::invalidArgument(['seats' => $words], 'A program limits its seats by its own number or by numbers on its pricing levels, never both.');
    }

    /**
     * Give a program its levels whole, in the open transaction: each level sent named by an id of the
     * program's own is kept and changed, and offered again where it was retired; one with no id is made; one
     * of the program left out is retired. A level that does not change is not written.
     *
     * @param  int  $programKey  The program's row key.
     * @param  list<PricingLevelInput>  $levels  The levels, checked by {@see Refusal()}, one or more.
     * @return bool Whether anything was written.
     *
     * @throws \LogicException When no transaction is open, no level is given, or a level names an id that is
     *                         not the program's, which {@see unknownRefusal()} refuses first.
     */
    public function write(int $programKey, array $levels): bool
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('Pricing levels are written inside a transaction.');
        }
        if ($levels === []) {
            throw new \LogicException('A program keeps one pricing level at least.');
        }
        $existing = [];
        foreach (PricingLevel::query()->where('program_id', $programKey)->lockForUpdate()->get() as $row) {
            $existing[$row->public_id] = $row;
        }
        foreach ($levels as $level) {
            if ($level->id !== null && ! isset($existing[$level->id])) {
                throw new \LogicException('A pricing level kept is one of its record\'s own.');
            }
        }
        $written = false;
        $kept = [];
        foreach ($levels as $place => $level) {
            $row = $level->id === null ? new PricingLevel(['program_id' => $programKey, 'seat_tax_class_key' => $level->seatTaxClassKey, 'seat_tax_class_advised_by' => $level->seatTaxClassAdvisedBy, 'materials_fee_tax_class_key' => $level->materialsFeeTaxClassKey, 'materials_fee_tax_class_advised_by' => $level->materialsFeeTaxClassAdvisedBy]) : $existing[$level->id];
            $row->fill([
                'position' => $place,
                'name' => $level->name === null || trim($level->name) === '' ? null : trim($level->name),
                'description' => $level->description === null || trim($level->description) === '' ? null : trim($level->description),
                ...self::columns('member_price', $level->memberPrice),
                ...self::columns('nonmember_price', $level->nonmemberPrice),
                ...self::columns('materials_fee', $level->materialsFee),
                'registration_limit' => $level->limit,
                'retired_at' => null,
            ]);
            if (! $row->exists || $row->isDirty()) {
                $row->save();
                $written = true;
            }
            $kept[$row->public_id] = true;
        }
        $now = CarbonImmutable::instance($this->clock->now());
        foreach ($existing as $id => $row) {
            if (! isset($kept[$id]) && $row->retired_at === null) {
                $row->retired_at = $now;
                $row->save();
                $written = true;
            }
        }

        return $written;
    }

    /**
     * The refusal of a level sent with an id that is not one of the program's levels: any id, for a program
     * not made yet.
     *
     * @param  ?int  $programKey  The program's row key; null for a program not made yet.
     * @param  list<PricingLevelInput>  $levels  The levels sent.
     * @return ?Refusal `unknownReference` naming the level's id; null where every id is the program's.
     */
    public function unknownRefusal(?int $programKey, array $levels): ?Refusal
    {
        $sent = array_values(array_filter(array_map(static fn (PricingLevelInput $level): ?string => $level->id, $levels), static fn (?string $id): bool => $id !== null));
        $known = $sent === [] || $programKey === null ? [] : PricingLevel::query()
            ->where('program_id', $programKey)->whereIn('public_id', $sent)->pluck('public_id')->all();
        foreach ($levels as $place => $level) {
            if ($level->id !== null && ! in_array($level->id, $known, true)) {
                return new Refusal(RefusalCode::UnknownReference, 'That names nothing on record that is in use.', self::FIELD.".{$place}.id names no pricing level of this record.", [self::FIELD.".{$place}.id" => 'No option of this record has that id.']);
            }
        }

        return null;
    }

    /**
     * The level of a program whose line is set apart in a tax class, locked for the change: the one named,
     * retired or not, or the one it offers where it offers one and none is named.
     *
     * @param  int  $programKey  The program's row key.
     * @param  ?string  $levelId  The level's public id; null for the one level offered.
     * @return PricingLevel|Refusal A refusal: `unknownReference` naming `pricingLevelId` for an id of none
     *                              of its levels; `invalidArgument` naming it where none is named and several are
     *                              offered.
     */
    public function lockedToSetApart(int $programKey, ?string $levelId): PricingLevel|Refusal
    {
        $levels = PricingLevel::query()->where('program_id', $programKey)->orderBy('id')->lockForUpdate()->get();
        if ($levelId !== null) {
            return $levels->firstWhere('public_id', $levelId) ?? new Refusal(RefusalCode::UnknownReference, 'That names nothing on record that is in use.', 'pricingLevelId names no pricing level of this record.', ['pricingLevelId' => 'No option of this record has that id.']);
        }
        $offered = $levels->whereNull('retired_at')->values();

        $only = $offered->count() === 1 ? $offered->first() : null;

        return $only ?? StandardRefusals::invalidArgument(['pricingLevelId' => 'Name the option whose line is set apart.'], 'The record offers several pricing levels, so the one whose line is set apart is named.');
    }

    /**
     * Give a session that is over or canceled copies of its program's levels as they stand, each a level of
     * its own with its prices, number, tax classes and retirement, in the open transaction, and move what
     * names a program's level at that class onto its copy: its registrations, the seats its purchases hold
     * and its places waiting (EVT-43, P6). A class that has levels of its own already is left as it is.
     *
     * @param  int  $sessionKey  The session's row key.
     * @param  list<PricingLevelDetails>  $levels  Its program's levels, the retired among them.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function recordOnClass(int $sessionKey, array $levels): void
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A class records its levels inside a transaction.');
        }
        if (PricingLevel::query()->where('session_id', $sessionKey)->exists()) {
            return;
        }
        $copies = [];
        foreach ($levels as $level) {
            $row = new PricingLevel([
                'session_id' => $sessionKey,
                'position' => $level->position,
                'name' => $level->name,
                'description' => $level->description,
                ...self::columns('member_price', $level->memberPrice),
                ...self::columns('nonmember_price', $level->nonmemberPrice),
                ...self::columns('materials_fee', $level->materialsFee),
                'registration_limit' => $level->limit,
                'retired_at' => $level->retired ? CarbonImmutable::instance($this->clock->now()) : null,
                'seat_tax_class_key' => $level->seatTaxClassKey,
                'seat_tax_class_advised_by' => $level->seatTaxClassAdvisedBy,
                'materials_fee_tax_class_key' => $level->materialsFeeTaxClassKey,
                'materials_fee_tax_class_advised_by' => $level->materialsFeeTaxClassAdvisedBy,
            ]);
            $row->save();
            $copies[$level->key] = $row->id;
        }
        foreach (Registration::query()->where('session_id', $sessionKey)->whereIn('pricing_level_id', array_keys($copies))->orderBy('id')->lockForUpdate()->get() as $registration) {
            $registration->pricing_level_id = $copies[$registration->pricing_level_id];
            $registration->save();
        }
        $purchases = SessionPurchase::query()->where('session_id', $sessionKey)->pluck('id')->all();
        foreach (SessionPurchaseSeat::query()->whereIn('session_purchase_id', $purchases)->whereIn('pricing_level_id', array_keys($copies))->orderBy('id')->lockForUpdate()->get() as $seats) {
            $seats->pricing_level_id = $copies[$seats->pricing_level_id];
            $seats->save();
        }
        foreach (SessionWaitlistEntry::query()->where('session_id', $sessionKey)->whereIn('pricing_level_id', array_keys($copies))->orderBy('id')->lockForUpdate()->get() as $entry) {
            $entry->pricing_level_id = $copies[(int) $entry->pricing_level_id];
            $entry->save();
        }
    }

    /**
     * A level as the events part reads it.
     *
     * @param  PricingLevel  $row  The level.
     */
    public static function getDetails(PricingLevel $row): PricingLevelDetails
    {
        return new PricingLevelDetails(
            $row->id,
            $row->public_id,
            $row->position,
            $row->name,
            $row->description,
            $row->memberPrice(),
            $row->nonmemberPrice(),
            $row->materialsFee(),
            $row->registration_limit,
            $row->retired_at !== null,
            $row->seat_tax_class_key,
            $row->seat_tax_class_advised_by,
            $row->materials_fee_tax_class_key,
            $row->materials_fee_tax_class_advised_by,
        );
    }

    /**
     * The levels of some owners by one column.
     *
     * @param  string  $column  `program_id` or `session_id`.
     * @param  list<int>  $keys  The owners' row keys.
     * @return array<int, list<PricingLevelDetails>> By the owners' row keys, every owner given among them.
     */
    private function of(string $column, array $keys): array
    {
        $levels = array_fill_keys($keys, []);
        if ($keys === []) {
            return $levels;
        }
        $rows = PricingLevel::query()->whereIn($column, array_values(array_unique($keys)))
            ->orderByRaw('retired_at IS NOT NULL')->orderBy('position')->orderBy('id')->get();
        foreach ($rows as $row) {
            $levels[(int) $row->getAttribute($column)][] = self::getDetails($row);
        }

        return $levels;
    }

    /**
     * The two columns of a price: both null for none.
     *
     * @param  string  $stem  The columns' stem.
     * @param  ?Money  $price  The price; null for none.
     * @return array<string, int|string|null>
     */
    private static function columns(string $stem, ?Money $price): array
    {
        return ["{$stem}_amount" => $price?->amount, "{$stem}_currency" => $price?->currency];
    }
}
